<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessFehler;
use Symfony\Component\Process\Process;

/**
 * Fügt PDFs mit dem Programm `qpdf` zu einer PDF zusammen (Bewerbungsmappe, #217, Konzept § 4.11). `qpdf` steht im
 * Produktions- und im Dev-Image (Debian-Paket); es liest auch neuere PDF-Versionen mit Objekt-Streams.
 *
 * Kleine Schäden, die qpdf selbst repariert (Rückgabewert 3, nur Warnungen), gelten als gelesen. Scheitert das
 * Zusammenfügen, prüft es jede PDF einzeln, um die nicht lesbaren zu benennen (PdfNichtLesbar). Ist qpdf selbst
 * gestört (fehlt, Zeitüberschreitung, scheitert ohne nicht lesbares PDF), wirft es QpdfGescheitert.
 */
final readonly class Qpdf
{
    /** qpdf: Rückgabewert bei Warnungen, Ausgabe trotzdem geschrieben */
    private const int NUR_WARNUNGEN = 3;

    /** Shell-Konvention: Programm nicht ausführbar (126) bzw. nicht gefunden (127) */
    private const array NICHT_AUSFUEHRBAR = [126, 127];

    /**
     * @param string $programm        Pfad oder Name des Programms (in den Tests ein Ersatz)
     * @param float  $timeoutSekunden je Aufruf von qpdf
     */
    public function __construct(
        private string $programm = 'qpdf',
        private float $timeoutSekunden = 120.0,
    ) {
    }

    /**
     * @param list<string> $pdfs Inhalte der PDFs in der Reihenfolge der Mappe
     *
     * @return string die zusammengefügte PDF
     *
     * @throws PdfNichtLesbar  eines oder mehrere PDFs sind nicht lesbar
     * @throws QpdfGescheitert qpdf selbst ist gestört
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
                $fehler = trim($prozess->getErrorOutput()) ?: \sprintf('qpdf endete mit Rückgabewert %d.', (int) $prozess->getExitCode());
                if ([] === $nichtLesbar) {
                    throw new QpdfGescheitert('qpdf ist gescheitert, obwohl jedes PDF einzeln lesbar ist.', $fehler);
                }

                throw new PdfNichtLesbar($nichtLesbar, $fehler);
            }

            $inhalt = @file_get_contents($ziel);
            if (false === $inhalt) {
                throw new QpdfGescheitert('qpdf hat keine zusammengefügte PDF geschrieben.');
            }

            return $inhalt;
        } finally {
            $dateisystem->remove($verzeichnis);
        }
    }

    /**
     * @param list<string> $pfade
     *
     * @throws QpdfGescheitert
     */
    private function qpdf(array $pfade, string $ziel): Process
    {
        $prozess = new Process([$this->programm, '--empty', '--pages', ...$pfade, '--', $ziel], timeout: $this->timeoutSekunden);
        try {
            $prozess->run();
        } catch (ProcessTimedOutException $e) {
            throw new QpdfGescheitert(\sprintf('qpdf hat zu lange gebraucht (Grenze %s s).', str_replace('.', ',', (string) $this->timeoutSekunden)), previous: $e);
        } catch (ProcessFehler $e) {
            throw new QpdfGescheitert('qpdf ist nicht installiert oder lässt sich nicht starten.', $e->getMessage(), $e);
        }
        if (\in_array($prozess->getExitCode(), self::NICHT_AUSFUEHRBAR, true)) {
            throw new QpdfGescheitert('qpdf ist nicht installiert oder lässt sich nicht starten.', trim($prozess->getErrorOutput()) ?: \sprintf('Rückgabewert %d', (int) $prozess->getExitCode()));
        }

        return $prozess;
    }

    private function gelesen(Process $prozess): bool
    {
        return \in_array($prozess->getExitCode(), [0, self::NUR_WARNUNGEN], true);
    }
}
