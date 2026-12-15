<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Fügt PDFs mit dem Programm `qpdf` zu einer PDF zusammen (Bewerbungsmappe, #217, Konzept § 4.11). `qpdf` steht im
 * Produktions- und im Dev-Image (Debian-Paket); es liest auch neuere PDF-Versionen mit Objekt-Streams.
 *
 * Kleine Schäden, die qpdf selbst repariert (Rückgabewert 3, nur Warnungen), gelten als gelesen. Scheitert das
 * Zusammenfügen, prüft es jede PDF einzeln, um die nicht lesbaren zu benennen.
 */
final class Qpdf
{
    private const int TIMEOUT_SEKUNDEN = 120;

    /** qpdf: Rückgabewert bei Warnungen, Ausgabe trotzdem geschrieben */
    private const int NUR_WARNUNGEN = 3;

    /**
     * @param list<string> $pdfs Inhalte der PDFs in der Reihenfolge der Mappe
     *
     * @return string die zusammengefügte PDF
     *
     * @throws PdfNichtLesbar
     */
    public function zusammenfuegen(array $pdfs): string
    {
        $dateisystem = new Filesystem();
        $verzeichnis = $dateisystem->tempnam(sys_get_temp_dir(), 'mappe-');
        $dateisystem->remove($verzeichnis);
        $dateisystem->mkdir($verzeichnis, 0o700);

        try {
            $pfade = [];
            foreach ($pdfs as $nummer => $pdf) {
                $pfad = \sprintf('%s/%03d.pdf', $verzeichnis, $nummer);
                $dateisystem->dumpFile($pfad, $pdf);
                $pfade[] = $pfad;
            }

            $ziel = $verzeichnis.'/mappe.pdf';
            $prozess = $this->qpdf($pfade, $ziel);
            if (!$this->gelesen($prozess)) {
                $nichtLesbar = [];
                foreach ($pfade as $position => $pfad) {
                    if (!$this->gelesen($this->qpdf([$pfad], $verzeichnis.'/einzeln.pdf'))) {
                        $nichtLesbar[] = $position;
                    }
                }

                throw new PdfNichtLesbar($nichtLesbar, trim($prozess->getErrorOutput()) ?: 'qpdf ist gescheitert.');
            }

            $inhalt = file_get_contents($ziel);
            if (false === $inhalt) {
                throw new \RuntimeException('Die zusammengefügte PDF lässt sich nicht lesen.');
            }

            return $inhalt;
        } finally {
            $dateisystem->remove($verzeichnis);
        }
    }

    /**
     * @param list<string> $pfade
     */
    private function qpdf(array $pfade, string $ziel): Process
    {
        $prozess = new Process(['qpdf', '--empty', '--pages', ...$pfade, '--', $ziel], timeout: self::TIMEOUT_SEKUNDEN);
        $prozess->run();

        return $prozess;
    }

    private function gelesen(Process $prozess): bool
    {
        return \in_array($prozess->getExitCode(), [0, self::NUR_WARNUNGEN], true);
    }
}
