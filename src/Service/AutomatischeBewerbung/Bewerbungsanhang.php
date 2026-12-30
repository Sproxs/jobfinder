<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\DokumentArt;
use App\Entity\Sichtung;
use App\Entity\Wartegrund;
use App\Service\Dokument\Dokumenteintrag;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Dokument\DokumentNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Mappe\BildNichtLesbar;
use App\Service\Mappe\Bildseite;
use App\Service\Mappe\Mappenauswahl;
use App\Service\Mappe\PdfNichtLesbar;
use App\Service\Mappe\Qpdf;
use App\Service\Mappe\QpdfGescheitert;

/**
 * Bildet den Anhang einer Bewerbung (Konzept § 4.12, Festlegung 7, #303):
 *
 * - nur die allgemeinen Dokumente des Jobsuchenden, die als Standard markiert sind (nicht die eines Treffers, kein
 *   Anschreiben als PDF: das Anschreiben ist der Mailtext);
 * - alle Dokumente der Art Lebenslauf zusammen als „Lebenslauf.pdf“, Zeugnisse und Sonstiges zusammen als
 *   „Zeugnisse.pdf“, jeweils in Mappen-Reihenfolge und gebildet wie die Bewerbungsmappe (Bilder als A4-Seite, mit qpdf
 *   zusammengefügt);
 * - ohne Lebenslauf, über 10 MB zusammen oder mit einem nicht lesbaren Dokument wird nichts verschickt; die Bewerbung
 *   wartet dann mit dem Grund (AnhangNichtMoeglich).
 */
final readonly class Bewerbungsanhang
{
    /** Höchstens so viele Bytes zusammen (Festlegung 7) */
    public const int HOECHSTENS_BYTES = 10 * 1024 * 1024;

    public const string DATEI_LEBENSLAUF = 'Lebenslauf.pdf';
    public const string DATEI_ZEUGNISSE = 'Zeugnisse.pdf';

    public function __construct(
        private Dokumentenablage $ablage,
        private ApiKeyVerschluesselung $verschluesselung,
        private Qpdf $qpdf,
    ) {
    }

    /**
     * @throws AnhangNichtMoeglich
     * @throws QpdfGescheitert     qpdf selbst ist gestört; kein Grund zu warten, später noch einmal versuchen
     */
    public function bilden(Sichtung $sichtung): Anhang
    {
        $standard = array_values(array_filter(
            array_map(static fn ($eintrag): Dokumenteintrag => $eintrag->dokument, Mappenauswahl::aus($this->ablage->fuerMappe($sichtung), (int) $sichtung->getId())),
            static fn (Dokumenteintrag $dokument): bool => null === $dokument->sichtungId && $dokument->standard && DokumentArt::Anschreiben !== $dokument->art,
        ));
        $lebenslauf = array_values(array_filter($standard, static fn (Dokumenteintrag $dokument): bool => DokumentArt::Lebenslauf === $dokument->art));
        $zeugnisse = array_values(array_filter($standard, static fn (Dokumenteintrag $dokument): bool => DokumentArt::Lebenslauf !== $dokument->art));
        if ([] === $lebenslauf) {
            throw new AnhangNichtMoeglich(Wartegrund::LebenslaufFehlt);
        }
        if (array_sum(array_map(static fn (Dokumenteintrag $dokument): int => $dokument->groesse, $standard)) > self::HOECHSTENS_BYTES) {
            // Schon die Dateien selbst sind zu groß; nichts entschlüsseln
            throw new AnhangNichtMoeglich(Wartegrund::AnhangZuGross);
        }

        $dateien = [];
        $eintraege = [];
        foreach ([self::DATEI_LEBENSLAUF => $lebenslauf, self::DATEI_ZEUGNISSE => $zeugnisse] as $dateiname => $dokumente) {
            if ([] === $dokumente) {
                continue;
            }
            $pdfs = [];
            foreach ($dokumente as $dokument) {
                [$pdf, $inhalt] = $this->alsPdf($sichtung, $dokument);
                $pdfs[] = $pdf;
                $eintraege[] = [
                    'dokument_id' => $dokument->id,
                    'art' => $dokument->art->value,
                    'name' => $this->verschluesselung->verschluesseln((string) $dokument->name),
                    'pruefsumme' => hash('sha256', $inhalt),
                ];
            }
            try {
                $dateien[] = new Anhangdatei($dateiname, $this->qpdf->zusammenfuegen($pdfs));
            } catch (PdfNichtLesbar) {
                throw new AnhangNichtMoeglich(Wartegrund::AnhangNichtLesbar);
            }
        }

        $anhang = new Anhang($dateien, $eintraege);
        if ($anhang->groesse() > self::HOECHSTENS_BYTES) {
            throw new AnhangNichtMoeglich(Wartegrund::AnhangZuGross);
        }

        return $anhang;
    }

    /**
     * @return array{string, string} die Seite(n) als PDF und der Inhalt der Datei
     *
     * @throws AnhangNichtMoeglich
     */
    private function alsPdf(Sichtung $sichtung, Dokumenteintrag $dokument): array
    {
        try {
            $datei = $this->ablage->datei($sichtung->getJobsuchender(), $dokument->id);
        } catch (DokumentNichtEntschluesselbar) {
            $datei = null;
        }
        if (null === $datei || null === $dokument->name) {
            throw new AnhangNichtMoeglich(Wartegrund::AnhangNichtLesbar);
        }
        if ('application/pdf' === $datei->mimeTyp) {
            return [$datei->inhalt, $datei->inhalt];
        }
        try {
            return [Bildseite::seite($datei->inhalt, $datei->mimeTyp), $datei->inhalt];
        } catch (BildNichtLesbar) {
            throw new AnhangNichtMoeglich(Wartegrund::AnhangNichtLesbar);
        }
    }
}
