<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildAlsPdf;
use App\Service\Mappe\PdfNichtLesbar;
use App\Service\Mappe\Qpdf;
use App\Service\Mappe\QpdfGescheitert;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Zusammenfügen der PDFs einer Bewerbungsmappe mit qpdf (#217, Konzept § 4.11), mit kleinen Fixture-Dateien in PDF 1.4
 * und 1.7 (mit Objekt-Streams).
 */
final class QpdfTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/mappe/';

    public function testFuegtPdfsInDerGegebenenReihenfolgeZusammen(): void
    {
        $pdf = (new Qpdf())->zusammenfuegen([
            self::fixture('anschreiben-1.4.pdf'),
            self::fixture('lebenslauf-1.7.pdf'),
            BildAlsPdf::seite(self::fixture('zeugnis.jpg'), 'image/jpeg'),
            BildAlsPdf::seite(self::fixture('zeugnis.png'), 'image/png'),
        ]);

        self::assertStringStartsWith('%PDF-', $pdf);
        $seiten = self::seiten($pdf);
        self::assertCount(4, $seiten);
        self::assertStringContainsString('Anschreiben PDF 1.4', $seiten[0]);
        self::assertStringContainsString('Lebenslauf PDF 1.7', $seiten[1]);
        self::assertStringContainsString('/Bild Do', $seiten[2]);
        self::assertStringContainsString('/Bild Do', $seiten[3]);
    }

    public function testBeschaedigtesPdfWirdMitSeinerPositionGemeldet(): void
    {
        try {
            (new Qpdf())->zusammenfuegen([
                self::fixture('anschreiben-1.4.pdf'),
                self::fixture('kaputt.pdf'),
                self::fixture('lebenslauf-1.7.pdf'),
                self::fixture('passwort.pdf'),
            ]);
            self::fail('Erwartet: PdfNichtLesbar');
        } catch (PdfNichtLesbar $e) {
            self::assertSame([1, 3], $e->positionen);
        }
    }

    public function testFehlendesQpdfMeldetKeinePdfAlsNichtLesbar(): void
    {
        $this->expectException(QpdfGescheitert::class);
        $this->expectExceptionMessage('nicht installiert');

        (new Qpdf('/nicht/vorhanden/qpdf'))->zusammenfuegen([self::fixture('anschreiben-1.4.pdf')]);
    }

    public function testZeitueberschreitungWirdZuQpdfGescheitert(): void
    {
        $this->expectException(QpdfGescheitert::class);
        $this->expectExceptionMessage('zu lange gebraucht');

        (new Qpdf(self::ersatzprogramm('sleep 5'), 0.5))->zusammenfuegen([self::fixture('anschreiben-1.4.pdf')]);
    }

    public function testScheitertNurDasZusammenfuegenWirdDasZuQpdfGescheitert(): void
    {
        // Mehr als eine Eingabe (--empty --pages a b -- ziel, 6 Argumente): Fehler; jede einzeln (5): in Ordnung
        $programm = self::ersatzprogramm('if [ "$#" -gt 5 ]; then echo "kaputt" >&2; exit 2; fi; exit 0');

        $this->expectException(QpdfGescheitert::class);
        try {
            (new Qpdf($programm))->zusammenfuegen([self::fixture('anschreiben-1.4.pdf'), self::fixture('lebenslauf-1.7.pdf')]);
        } catch (QpdfGescheitert $e) {
            self::assertSame('qpdf ist gescheitert, obwohl jedes PDF einzeln lesbar ist.', $e->grund);
            self::assertStringContainsString('kaputt', $e->getMessage());

            throw $e;
        }
    }

    /**
     * Ein Shell-Skript statt qpdf, das nach dem Test wieder verschwindet.
     */
    private static function ersatzprogramm(string $befehl): string
    {
        $pfad = sys_get_temp_dir().'/qpdf-ersatz-'.bin2hex(random_bytes(6));
        file_put_contents($pfad, "#!/bin/sh\n".$befehl."\n");
        chmod($pfad, 0o700);
        register_shutdown_function(static fn () => @unlink($pfad));

        return $pfad;
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }

    /**
     * Der unkomprimierte Inhalt jeder Seite (qpdf --qdf), damit sich Text und Bildaufruf prüfen lassen.
     *
     * @return list<string>
     */
    private static function seiten(string $pdf): array
    {
        $verzeichnis = sys_get_temp_dir().'/qpdf-test-'.bin2hex(random_bytes(4));
        mkdir($verzeichnis);
        try {
            file_put_contents($verzeichnis.'/mappe.pdf', $pdf);
            $seiten = [];
            for ($seite = 1; $seite <= 10; ++$seite) {
                $prozess = new Process(['qpdf', '--qdf', '--object-streams=disable', '--empty', '--pages', $verzeichnis.'/mappe.pdf', (string) $seite, '--', $verzeichnis.'/seite.pdf']);
                $prozess->run();
                if (!$prozess->isSuccessful()) {
                    break;
                }
                $seiten[] = (string) file_get_contents($verzeichnis.'/seite.pdf');
            }

            return $seiten;
        } finally {
            array_map(unlink(...), glob($verzeichnis.'/*') ?: []);
            rmdir($verzeichnis);
        }
    }
}
