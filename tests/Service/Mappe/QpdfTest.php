<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildAlsPdf;
use App\Service\Mappe\PdfNichtLesbar;
use App\Service\Mappe\Qpdf;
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
