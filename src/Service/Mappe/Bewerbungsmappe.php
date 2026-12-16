<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use App\Entity\DokumentArt;
use App\Entity\Mappe;
use App\Entity\MappeFormat;
use App\Entity\Sichtung;
use App\Repository\MappeRepository;
use App\Service\Dokument\Dateityp;
use App\Service\Dokument\Dokumenteintrag;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Dokument\DokumentNichtEntschluesselbar;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Bewerbungsmappe eines Treffers (Glossar „Bewerbungsmappe“, Konzept § 4.11, #217): Auswahl der Dokumente, Erstellen
 * als eine PDF oder als ZIP und Festhalten jedes Downloads.
 *
 * - PDF: alle Dokumente hintereinander, jedes Bild als eigene Seite in A4 (BildAlsPdf), zusammengefügt mit qpdf.
 *   Lässt sich ein Dokument nicht übernehmen (beschädigt, mit Passwort geschützt, Bild in unbekannter Form), nennt die
 *   Meldung es; das ZIP geht trotzdem.
 * - ZIP: die Dateien unverändert, mit vorangestellter Nummer in Mappen-Reihenfolge und dem Titel als Dateinamen.
 * - Festgehalten wird je Download: Zeitpunkt, Format und je Dokument ID, Art, Name (verschlüsselt) und SHA-256 des
 *   Inhalts. Die Datei selbst wird nicht gespeichert. Ein gescheiterter Versuch wird nicht festgehalten.
 *
 * Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 */
final readonly class Bewerbungsmappe
{
    public function __construct(
        private Dokumentenablage $ablage,
        private ApiKeyVerschluesselung $verschluesselung,
        private Qpdf $qpdf,
        private MappeRepository $mappen,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Die Dokumente zur Wahl in Mappen-Reihenfolge, mit Vorauswahl.
     *
     * @return list<Mappendokument>
     */
    public function auswahl(Sichtung $sichtung): array
    {
        return Mappenauswahl::aus($this->ablage->fuerMappe($sichtung), $this->sichtungId($sichtung));
    }

    /**
     * Erstellt die Mappe aus den gewählten Dokumenten (in Mappen-Reihenfolge, gleich in welcher Reihenfolge die IDs
     * kommen) und hält den Download fest.
     *
     * @param list<int> $dokumentIds
     *
     * @throws MappeNichtErstellbar  nichts gewählt, ein Dokument nicht entschlüsselbar oder (PDF) nicht lesbar
     * @throws \OutOfBoundsException eine ID steht in dieser Mappe nicht zur Wahl
     */
    public function erstellen(Sichtung $sichtung, array $dokumentIds, MappeFormat $format): Mappendatei
    {
        // Auswählen, Laden und Festhalten in einer Transaktion: Die gewählten Dokumente sind darin gesperrt (FOR SHARE),
        // ein gleichzeitiges Löschen oder Ersetzen wartet, bis die Mappe festgehalten ist, und setzt dann ihre
        // dokument_id auf null (Konzept § 5). Über die Verbindung statt wrapInTransaction, weil eine Ausnahme darin
        // (etwa ein beschädigtes PDF) sonst den EntityManager schlösse.
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $datei = $this->erstellenGesperrt($sichtung, $dokumentIds, $format);
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }

        return $datei;
    }

    /**
     * @param list<int> $dokumentIds
     *
     * @throws MappeNichtErstellbar
     * @throws \OutOfBoundsException
     */
    private function erstellenGesperrt(Sichtung $sichtung, array $dokumentIds, MappeFormat $format): Mappendatei
    {
        $ids = array_values(array_unique($dokumentIds));
        if ([] !== $ids) {
            $this->entityManager->getConnection()->executeQuery(
                'SELECT id FROM dokument WHERE jobsuchender_id = :jobsuchender AND id IN (:ids) FOR SHARE',
                ['jobsuchender' => $sichtung->getJobsuchender()->getId(), 'ids' => $ids],
                ['ids' => ArrayParameterType::INTEGER],
            );
        }

        $gewaehlt = [];
        foreach ($this->auswahl($sichtung) as $eintrag) {
            if (\in_array($eintrag->dokument->id, $ids, true)) {
                $gewaehlt[] = $eintrag->dokument;
            }
        }
        if (\count($gewaehlt) !== \count($ids)) {
            throw new \OutOfBoundsException('Ein gewähltes Dokument steht in dieser Mappe nicht zur Wahl.');
        }
        if ([] === $gewaehlt) {
            throw new MappeNichtErstellbar('Wähle mindestens ein Dokument für die Mappe aus.');
        }

        $dateien = [];
        $nichtEntschluesselbar = [];
        foreach ($gewaehlt as $dokument) {
            try {
                $datei = $this->ablage->datei($sichtung->getJobsuchender(), $dokument->id);
            } catch (DokumentNichtEntschluesselbar) {
                $datei = null;
            }
            if (null === $datei || null === $dokument->name) {
                $nichtEntschluesselbar[] = self::bezeichnung($dokument);
                continue;
            }
            $dateien[] = $datei->inhalt;
        }
        if ([] !== $nichtEntschluesselbar) {
            $eins = 1 === \count($nichtEntschluesselbar);
            throw new MappeNichtErstellbar(\sprintf('Die Mappe lässt sich nicht erstellen: %s %s nicht entschlüsseln. Wähl %s ab oder lösch %3$s und lade %3$s neu hoch.', implode(', ', $nichtEntschluesselbar), $eins ? 'lässt sich' : 'lassen sich', $eins ? 'es' : 'sie'));
        }

        $datei = match ($format) {
            MappeFormat::Pdf => $this->pdf($sichtung, $gewaehlt, $dateien),
            MappeFormat::Zip => $this->zip($sichtung, $gewaehlt, $dateien),
        };

        $eintraege = [];
        foreach ($gewaehlt as $position => $dokument) {
            $eintraege[] = [
                'dokument_id' => $dokument->id,
                'art' => $dokument->art->value,
                'name' => $this->verschluesselung->verschluesseln((string) $dokument->name),
                'pruefsumme' => hash('sha256', $dateien[$position]),
            ];
        }
        $this->entityManager->persist(new Mappe($sichtung, $format, $eintraege, $this->clock->now()));
        $this->entityManager->flush();

        return $datei;
    }

    /**
     * Die festgehaltenen Downloads des Treffers, neueste zuerst.
     *
     * @return list<FestgehalteneMappe>
     */
    public function festgehaltene(Sichtung $sichtung): array
    {
        $mappen = $this->mappen->vonSichtung($sichtung);

        return array_map(fn (Mappe $mappe): FestgehalteneMappe => new FestgehalteneMappe(
            $mappe->getHeruntergeladenAm(),
            $mappe->getFormat(),
            array_map(fn (array $eintrag): FestgehaltenesDokument => new FestgehaltenesDokument(
                DokumentArt::tryFrom($eintrag['art']) ?? DokumentArt::Sonstiges,
                $this->entschluesselt($eintrag['name']),
                $eintrag['pruefsumme'],
                null === $eintrag['dokument_id'],
            ), $mappe->getDokumente()),
        ), $mappen);
    }

    /**
     * @param list<Dokumenteintrag> $dokumente
     * @param list<string>          $dateien   Inhalte in derselben Reihenfolge
     */
    private function pdf(Sichtung $sichtung, array $dokumente, array $dateien): Mappendatei
    {
        // Jedes Bild wird zur PDF-Seite; danach fügt qpdf alle lesbaren zusammen. Scheitert etwas, nennt die Meldung
        // alle betroffenen Dokumente, auch wenn Bild und PDF zugleich scheitern.
        $pdfs = [];
        $fehler = [];
        foreach ($dokumente as $position => $dokument) {
            if ('application/pdf' === $dokument->mimeTyp) {
                $pdfs[$position] = $dateien[$position];
                continue;
            }
            try {
                $pdfs[$position] = BildAlsPdf::seite($dateien[$position], $dokument->mimeTyp);
            } catch (BildNichtLesbar $e) {
                $fehler[$position] = \sprintf('%s: %s', ucfirst(self::bezeichnung($dokument)), $e->getMessage());
            }
        }

        $positionen = array_keys($pdfs);
        $mappe = null;
        try {
            if ([] !== $pdfs) {
                $mappe = $this->qpdf->zusammenfuegen(array_values($pdfs));
            }
        } catch (PdfNichtLesbar $e) {
            foreach ($e->positionen as $index) {
                $position = $positionen[$index];
                $fehler[$position] = \sprintf('%s ist beschädigt oder mit einem Passwort geschützt.', ucfirst(self::bezeichnung($dokumente[$position])));
            }
        } catch (QpdfGescheitert $e) {
            // qpdf selbst ist gestört (fehlt, Zeitüberschreitung, scheitert ohne nicht lesbares PDF): kein Fehler des
            // Jobsuchenden, also ein Hinweis statt eines 500ers und ein Eintrag im Log für den Betrieb
            $this->logger->error('Bewerbungsmappe: qpdf ist gestört. {meldung}', ['meldung' => $e->getMessage(), 'exception' => $e]);

            throw new MappeNichtErstellbar(\sprintf('Die Mappe lässt sich gerade nicht als PDF zusammenfügen: %s Versuch es später noch einmal; als ZIP lässt sich die Mappe trotzdem herunterladen.', $e->grund), previous: $e);
        }

        if ([] === $fehler && null !== $mappe) {
            return new Mappendatei(self::dateiname($sichtung, 'pdf'), 'application/pdf', $mappe);
        }
        ksort($fehler);

        throw new MappeNichtErstellbar(\sprintf('Die Mappe lässt sich nicht als PDF zusammenfügen. %s Lade betroffene Dokumente neu hoch oder wähl sie ab; als ZIP lässt sich die Mappe trotzdem herunterladen.', implode(' ', $fehler)));
    }

    /**
     * @param list<Dokumenteintrag> $dokumente
     * @param list<string>          $dateien   Inhalte in derselben Reihenfolge
     */
    private function zip(Sichtung $sichtung, array $dokumente, array $dateien): Mappendatei
    {
        $dateisystem = new Filesystem();
        $pfad = $dateisystem->tempnam(sys_get_temp_dir(), 'mappe-', '.zip');
        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($pfad, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('Das ZIP der Mappe lässt sich nicht anlegen.');
            }
            foreach ($dokumente as $position => $dokument) {
                $name = \sprintf('%02d %s.%s', $position + 1, self::dateinamensteil((string) $dokument->name, 'Dokument'), Dateityp::endung($dokument->mimeTyp));
                $zip->addFromString($name, $dateien[$position]);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Das ZIP der Mappe lässt sich nicht schreiben.');
            }
            $inhalt = file_get_contents($pfad);
            if (false === $inhalt) {
                throw new \RuntimeException('Das ZIP der Mappe lässt sich nicht lesen.');
            }

            return new Mappendatei(self::dateiname($sichtung, 'zip'), 'application/zip', $inhalt);
        } finally {
            $dateisystem->remove($pfad);
        }
    }

    private function entschluesselt(string $name): ?string
    {
        try {
            return $this->verschluesselung->entschluesseln($name);
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }
    }

    private function sichtungId(Sichtung $sichtung): int
    {
        return $sichtung->getId() ?? throw new \LogicException('Die Sichtung hat keine ID.');
    }

    /**
     * „Bewerbungsmappe <Firma>.<endung>“.
     */
    private static function dateiname(Sichtung $sichtung, string $endung): string
    {
        return \sprintf('Bewerbungsmappe %s.%s', self::dateinamensteil($sichtung->getStellenansicht()->getFirma(), 'Firma'), $endung);
    }

    /**
     * Ein Name ohne Zeichen, die in Dateinamen stören (Pfadtrenner, Steuerzeichen, unter Windows verbotene Zeichen),
     * höchstens 100 Zeichen; leer wird zum Ersatz.
     */
    private static function dateinamensteil(string $name, string $ersatz): string
    {
        $name = (string) preg_replace('~[\x00-\x1F\x7F/\\\\:*?"<>|]+~u', ' ', mb_scrub($name, 'UTF-8'));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), ' .');
        $name = mb_substr($name, 0, 100);

        return '' === $name ? $ersatz : $name;
    }

    private static function bezeichnung(Dokumenteintrag $dokument): string
    {
        return null === $dokument->name
            ? \sprintf('ein Dokument der Art %s', $dokument->art->bezeichnung())
            : \sprintf('„%s“', $dokument->name);
    }
}
