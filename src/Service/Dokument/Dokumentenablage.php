<?php

declare(strict_types=1);

namespace App\Service\Dokument;

use App\Entity\Dokument;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\DokumentRepository;
use App\Repository\MappeRepository;
use App\Service\Backup\Dateigroesse;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Dokumentenablage eines Jobsuchenden (Konzept § 4.11, #211): Dateien hochladen, auflisten, herunterladen, löschen.
 * Allgemeine Dokumente gehören zur Seite „Unterlagen“; das fertige Anschreiben hängt an einem Treffer (#217) und zählt
 * zu denselben Grenzen.
 *
 * Erlaubt sind PDF, JPG und PNG, erkannt am Inhalt (Dateityp); höchstens 10 MB je Datei und 50 MB je Konto (Summe der
 * Größen vor der Verschlüsselung). Inhalt, Name und Dateiname verschlüsselt sie mit demselben Verfahren und
 * Server-Schlüssel wie Lebenslauf und API-Key (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL, ADR 0006). Ohne den
 * Schlüssel lässt sich nichts hochladen; lässt sich ein Dokument nicht entschlüsseln, steht es ohne Namen in der
 * Liste und lässt sich nur löschen.
 *
 * Jeder Zugriff geht über den Jobsuchenden: Dokumente anderer gibt es für ihn nicht.
 */
final readonly class Dokumentenablage
{
    /** Höchstgröße einer Datei: 10 MB */
    public const int MAX_DATEI = 10 * 1024 * 1024;

    /** Höchstsumme je Konto: 50 MB */
    public const int MAX_KONTO = 50 * 1024 * 1024;

    private const string NUR_PDF = 'Das Anschreiben muss ein PDF sein; erkannt wird der Typ am Inhalt, nicht an der Endung.';

    /** Höchstlänge von Name und Dateiname in Zeichen */
    private const int MAX_NAME = 200;

    public function __construct(
        private DokumentRepository $dokumente,
        private MappeRepository $mappen,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich nichts hochladen.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * Belegter Platz des Kontos in Byte.
     */
    public function belegt(Jobsuchender $jobsuchender): int
    {
        return $this->dokumente->belegt($jobsuchender);
    }

    /**
     * Hinweis zu einer Datei über 10 MB, mit dem belegten Platz des Kontos. Gilt auch, wenn PHP oder das Formular die
     * Datei schon ablehnt (dann ist ihre Größe nicht bekannt).
     *
     * @param int      $belegt  belegter Platz des Kontos in Byte
     * @param int|null $groesse Größe der Datei in Byte, falls bekannt
     */
    public static function meldungZuGross(int $belegt, ?int $groesse = null): string
    {
        return \sprintf(
            'Die Datei ist zu groß%s. Erlaubt sind höchstens %s je Datei; %s von %s belegt, noch frei: %s.',
            null === $groesse ? '' : ' ('.Dateigroesse::lesbar($groesse).')',
            Dateigroesse::lesbar(self::MAX_DATEI),
            Dateigroesse::lesbar($belegt),
            Dateigroesse::lesbar(self::MAX_KONTO),
            Dateigroesse::lesbar(max(0, self::MAX_KONTO - $belegt)),
        );
    }

    /**
     * Speichert ein allgemeines Dokument verschlüsselt.
     *
     * @param string $titel leer = Dateiname ohne Endung
     *
     * @return int ID des neuen Dokuments
     *
     * @throws DokumentAbgelehnt     bei anderem Dateityp oder über den Grenzen; nichts gespeichert
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function hochladen(Jobsuchender $jobsuchender, string $inhalt, string $dateiname, DokumentArt $art, string $titel, bool $standard): int
    {
        return $this->speichern($jobsuchender, null, $inhalt, $dateiname, $art, $titel, $standard);
    }

    /**
     * Speichert das fertige Anschreiben eines Treffers als PDF (#217) und ersetzt dabei ein vorhandenes. Es gelten die
     * Regeln der Ablage; der Platz des ersetzten Anschreibens zählt als frei. Der Titel ist der Dateiname ohne Endung.
     *
     * @return int ID des neuen Dokuments
     *
     * @throws DokumentAbgelehnt     kein PDF oder über den Grenzen; nichts gespeichert, das bisherige bleibt
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function anschreibenHochladen(Sichtung $sichtung, string $inhalt, string $dateiname): int
    {
        return $this->speichern($sichtung->getJobsuchender(), $sichtung, $inhalt, $dateiname, DokumentArt::Anschreiben, '', false);
    }

    /**
     * Das hochgeladene Anschreiben eines Treffers ohne Inhalt; null, wenn es keins gibt.
     */
    public function anschreiben(Sichtung $sichtung): ?Dokumenteintrag
    {
        $zeilen = $this->dokumente->zeilenDerSichtung($sichtung, DokumentArt::Anschreiben);

        return [] === $zeilen ? null : $this->eintragAus($zeilen[\count($zeilen) - 1]);
    }

    /**
     * Die Dokumente, die in der Mappe des Treffers zur Wahl stehen (allgemeine und die dieses Treffers), ohne Inhalt
     * und unsortiert; Reihenfolge und Vorauswahl legt die Mappenauswahl fest.
     *
     * @return list<Dokumenteintrag>
     */
    public function fuerMappe(Sichtung $sichtung): array
    {
        return array_map($this->eintragAus(...), $this->dokumente->zeilenFuerMappe($sichtung));
    }

    /**
     * Gemeinsamer Weg für allgemeine Dokumente und das Anschreiben eines Treffers.
     */
    private function speichern(Jobsuchender $jobsuchender, ?Sichtung $sichtung, string $inhalt, string $dateiname, DokumentArt $art, string $titel, bool $standard): int
    {
        if (!$this->istEingerichtet()) {
            throw new ServerSchluesselFehlt();
        }
        $mimeTyp = Dateityp::erkennen($inhalt) ?? throw new DokumentAbgelehnt(null === $sichtung ? 'Diese Datei ist kein PDF, JPG oder PNG. Erlaubt sind nur PDF, JPG oder PNG; erkannt wird der Typ am Inhalt, nicht an der Endung.' : self::NUR_PDF);
        if (null !== $sichtung && 'application/pdf' !== $mimeTyp) {
            throw new DokumentAbgelehnt(self::NUR_PDF);
        }
        $groesse = \strlen($inhalt);
        if ($groesse > self::MAX_DATEI) {
            throw new DokumentAbgelehnt(self::meldungZuGross($this->belegt($jobsuchender), $groesse));
        }

        $dateiname = self::dateinameBereinigen($dateiname, $mimeTyp);
        $name = self::einzeilig($titel);
        if ('' === $name) {
            $name = pathinfo($dateiname, \PATHINFO_FILENAME);
        }
        $name = mb_substr($name, 0, self::MAX_NAME);

        $dokument = new Dokument(
            $jobsuchender,
            $art,
            $this->verschluesselung->verschluesseln($name),
            $this->verschluesselung->verschluesseln($dateiname),
            $mimeTyp,
            $groesse,
            base64_decode($this->verschluesselung->verschluesseln($inhalt), true),
            $standard,
            $this->clock->now(),
            $sichtung,
        );

        // Gleichzeitige Uploads eines Kontos warten aufeinander, damit zusammen nicht mehr als 50 MB entstehen. Das
        // Ergebnis verlässt die Transaktion als Wert: Eine Ausnahme darin schlösse den EntityManager.
        // Ein Anschreiben ersetzt das bisherige des Treffers; dessen Platz zählt dabei als frei.
        $belegtBeiAblehnung = $this->entityManager->wrapInTransaction(function () use ($jobsuchender, $sichtung, $dokument, $groesse): ?int {
            $this->entityManager->getConnection()->executeQuery('SELECT id FROM jobsuchender WHERE id = :id FOR UPDATE', ['id' => $jobsuchender->getId()]);
            $ersetzt = null === $sichtung ? [] : $this->dokumente->zeilenDerSichtung($sichtung, DokumentArt::Anschreiben);
            $belegt = $this->belegt($jobsuchender) - array_sum(array_column($ersetzt, 'groesse'));
            if ($belegt + $groesse > self::MAX_KONTO) {
                return $belegt;
            }
            foreach ($ersetzt as $zeile) {
                $this->dokumente->loeschen($jobsuchender, $zeile['id']);
                $this->mappen->dokumentGeloescht($jobsuchender, $zeile['id']);
            }
            $this->entityManager->persist($dokument);
            $this->entityManager->flush();

            return null;
        });
        if (null !== $belegtBeiAblehnung) {
            throw new DokumentAbgelehnt(\sprintf('Die Datei (%s) passt nicht mehr in deine Unterlagen: Erlaubt sind höchstens %s je Konto, %s belegt, noch frei: %s. Lösch zuerst ein anderes Dokument.', Dateigroesse::lesbar($groesse), Dateigroesse::lesbar(self::MAX_KONTO), Dateigroesse::lesbar($belegtBeiAblehnung), Dateigroesse::lesbar(max(0, self::MAX_KONTO - $belegtBeiAblehnung))));
        }

        $id = $dokument->getId() ?? throw new \LogicException('Das Dokument hat nach dem Speichern keine ID.');
        // Den verschlüsselten Inhalt nicht im EntityManager halten (bis zu 10 MB).
        $this->entityManager->detach($dokument);

        return $id;
    }

    /**
     * Die allgemeinen Dokumente des Jobsuchenden (Seite „Unterlagen“) ohne Inhalt, nach Art (Mappen-Reihenfolge), innerhalb einer Art in der
     * Reihenfolge des Hochladens.
     *
     * @return list<Dokumenteintrag>
     */
    public function liste(Jobsuchender $jobsuchender): array
    {
        $eintraege = array_map($this->eintragAus(...), $this->dokumente->zeilen($jobsuchender));
        usort($eintraege, static fn (Dokumenteintrag $a, Dokumenteintrag $b): int => [$a->art->rang(), $a->hochgeladenAm, $a->id] <=> [$b->art->rang(), $b->hochgeladenAm, $b->id]);

        return $eintraege;
    }

    /**
     * Ein Dokument des Jobsuchenden ohne Inhalt; null, wenn es nicht ihm gehört.
     */
    public function eintrag(Jobsuchender $jobsuchender, int $id): ?Dokumenteintrag
    {
        $zeile = $this->dokumente->zeile($jobsuchender, $id);

        return null === $zeile ? null : $this->eintragAus($zeile);
    }

    /**
     * Das entschlüsselte Dokument; null, wenn es nicht dem Jobsuchenden gehört.
     *
     * @throws DokumentNichtEntschluesselbar
     */
    public function datei(Jobsuchender $jobsuchender, int $id): ?Dokumentdatei
    {
        $dokument = $this->dokumente->vonJobsuchendem($jobsuchender, $id);
        if (null === $dokument) {
            return null;
        }

        try {
            $datei = new Dokumentdatei(
                $this->verschluesselung->entschluesseln($dokument->getDateiname()),
                $dokument->getMimeTyp(),
                $this->verschluesselung->entschluesseln(base64_encode($dokument->getInhalt())),
            );
        } catch (ApiKeyNichtEntschluesselbar $e) {
            throw new DokumentNichtEntschluesselbar($e->getMessage(), previous: $e);
        } finally {
            // Den Inhalt nicht im EntityManager halten (bis zu 10 MB).
            $this->entityManager->detach($dokument);
        }

        return $datei;
    }

    /**
     * Löscht das Dokument, wenn es dem Jobsuchenden gehört; in festgehaltenen Mappen wird seine `dokument_id` null.
     *
     * @return bool false, wenn es nicht ihm gehört oder nicht existiert
     */
    public function loeschen(Jobsuchender $jobsuchender, int $id): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($jobsuchender, $id): bool {
            if (!$this->dokumente->loeschen($jobsuchender, $id)) {
                return false;
            }
            $this->mappen->dokumentGeloescht($jobsuchender, $id);

            return true;
        });
    }

    /**
     * @param array{id: int, art: DokumentArt|string, name: string, dateiname: string, mimeTyp: string, groesse: int, standard: bool, hochgeladenAm: \DateTimeImmutable, sichtungId: ?int} $zeile
     */
    private function eintragAus(array $zeile): Dokumenteintrag
    {
        try {
            $name = $this->verschluesselung->entschluesseln($zeile['name']);
            $dateiname = $this->verschluesselung->entschluesseln($zeile['dateiname']);
        } catch (ApiKeyNichtEntschluesselbar) {
            $name = null;
            $dateiname = null;
        }

        return new Dokumenteintrag(
            $zeile['id'],
            $zeile['art'] instanceof DokumentArt ? $zeile['art'] : DokumentArt::from($zeile['art']),
            $name,
            $dateiname,
            $zeile['mimeTyp'],
            $zeile['groesse'],
            $zeile['standard'],
            $zeile['hochgeladenAm'],
            null === $zeile['sichtungId'] ? null : (int) $zeile['sichtungId'],
        );
    }

    /**
     * Nur der letzte Teil eines Pfads (manche Browser schicken ihn mit), ohne Steuerzeichen; leer wird
     * „dokument.<endung>“.
     */
    private static function dateinameBereinigen(string $dateiname, string $mimeTyp): string
    {
        $teile = preg_split('~[/\\\\]~', $dateiname) ?: [];
        $dateiname = (string) end($teile);
        $dateiname = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($dateiname, 'UTF-8')));
        if ('' === $dateiname || '.' === $dateiname || '..' === $dateiname) {
            $dateiname = 'dokument.'.Dateityp::endung($mimeTyp);
        }

        return mb_substr($dateiname, 0, self::MAX_NAME);
    }

    /**
     * Zeilenumbrüche und Tabs werden zu Leerzeichen, mehrere Leerzeichen zu einem, außen keine.
     */
    private static function einzeilig(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/u', '', mb_scrub($text, 'UTF-8'))));
    }
}
