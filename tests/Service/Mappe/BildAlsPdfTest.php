<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildAlsPdf;
use App\Service\Mappe\BildNichtLesbar;
use App\Service\Mappe\PngBild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Ein Bild der Dokumentenablage wird für die Bewerbungsmappe zu einer PDF-Seite in A4 (#217, Konzept § 4.11).
 * Geprüft wird das Ergebnis mit `qpdf --check`, wie es auch beim Zusammenfügen liest.
 */
final class BildAlsPdfTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/mappe/';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bilder(): iterable
    {
        yield 'JPG in Farbe' => ['zeugnis.jpg', 'image/jpeg'];
        yield 'JPG in Graustufen' => ['grau.jpg', 'image/jpeg'];
        yield 'JPG in CMYK' => ['cmyk.jpg', 'image/jpeg'];
        yield 'PNG in Farbe' => ['zeugnis.png', 'image/png'];
        yield 'PNG in Graustufen' => ['grau.png', 'image/png'];
        yield 'PNG mit Palette' => ['palette.png', 'image/png'];
        yield 'PNG mit Transparenz' => ['transparent.png', 'image/png'];
        yield 'PNG mit 16 Bit je Kanal' => ['sechzehn-bit.png', 'image/png'];
        yield 'PNG mit Zeilensprung und Palette' => ['interlaced.png', 'image/png'];
        yield 'PNG mit Zeilensprung in RGB' => ['png/adam7-rgb-gefiltert.png', 'image/png'];
        yield 'PNG mit Zeilensprung, Alphakanal und 16 Bit' => ['png/adam7-rgba16.png', 'image/png'];
        yield 'PNG mit Zeilensprung in Graustufen mit 2 Bit' => ['png/adam7-grau2.png', 'image/png'];
        yield 'PNG mit Zeilensprung und transparenter Palette' => ['png/adam7-palette4.png', 'image/png'];
        yield 'PNG mit transparenter Palette' => ['png/flach-palette4.png', 'image/png'];
        yield 'PNG in Graustufen mit 2 Bit' => ['png/flach-grau2.png', 'image/png'];
        yield 'PNG in RGB mit transparenter Farbe' => ['png/rgb-farbschluessel.png', 'image/png'];
        yield 'PNG in Graustufen mit transparentem Grauwert' => ['png/grau-farbschluessel.png', 'image/png'];
    }

    #[DataProvider('bilder')]
    public function testJedesBildWirdEineGueltigePdfSeite(string $datei, string $mimeTyp): void
    {
        $pdf = BildAlsPdf::seite(self::fixture($datei), $mimeTyp);

        self::assertStringStartsWith('%PDF-', $pdf);
        [$code, $ausgabe] = self::qpdf(['--check'], $pdf);
        self::assertSame(0, $code, $ausgabe);
        self::assertStringContainsString('No syntax or stream encoding errors found', $ausgabe);
        [, $json] = self::qpdf(['--json=2', '--json-key=pages'], $pdf);
        $seiten = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($seiten);
        self::assertIsArray($seiten['pages']);
        self::assertCount(1, $seiten['pages']);
    }

    public function testHochformatFuelltEineA4SeiteImHochformat(): void
    {
        // zeugnis.png ist 80 × 120 Pixel
        $pdf = BildAlsPdf::seite(self::fixture('zeugnis.png'), 'image/png');

        self::assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $pdf);
        // Höhe begrenzt: 841,89 pt hoch, 561,26 pt breit, waagrecht zentriert
        self::assertMatchesRegularExpression('~q 561\.26 0 0 841\.89 17\.01 0\.00 cm /Bild Do Q~', $pdf);
    }

    public function testQuerformatKommtAufEineA4SeiteImQuerformat(): void
    {
        // zeugnis.jpg ist 120 × 80 Pixel
        $pdf = BildAlsPdf::seite(self::fixture('zeugnis.jpg'), 'image/jpeg');

        self::assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $pdf);
        // Höhe begrenzt: 595,28 pt hoch, 892,92 pt breit wäre zu breit, also Breite begrenzt: 841,89 × 561,26
        self::assertMatchesRegularExpression('~q 841\.89 0 0 561\.26 0\.00 17\.01 cm /Bild Do Q~', $pdf);
    }

    public function testTransparenzWirdAlsMaskeUebernommen(): void
    {
        $pdf = BildAlsPdf::seite(self::fixture('transparent.png'), 'image/png');

        self::assertStringContainsString('/SMask', $pdf);
    }

    public function testInterlacedPngWirdUebernommen(): void
    {
        $pdf = BildAlsPdf::seite(self::fixture('png/adam7-rgb.png'), 'image/png');

        // Ohne Zeilensprung in der PDF: die entpackten Pixel, zeilenweise, ohne PNG-Prädiktor
        self::assertStringNotContainsString('/Predictor', $pdf);
        self::assertSame(self::pixel('png/flach-rgb.png'), self::streamDaten($pdf, 5));
    }

    public function testTransparenteFarbenEinerPaletteWerdenZurMaske(): void
    {
        $pdf = BildAlsPdf::seite(self::fixture('png/flach-palette4.png'), 'image/png');

        self::assertStringContainsString('/SMask 6 0 R', $pdf);
        // tRNS: Index 0 ganz durchsichtig, Index 1 halb, die übrigen deckend; Index = (x·3 + y) mod 5
        $erwartet = '';
        for ($y = 0; $y < 11; ++$y) {
            for ($x = 0; $x < 13; ++$x) {
                $erwartet .= \chr([0, 0x80, 0xFF, 0xFF, 0xFF][($x * 3 + $y) % 5]);
            }
        }
        self::assertSame(bin2hex($erwartet), bin2hex(self::streamDaten($pdf, 6)));
    }

    public function testTransparenteFarbeOhnePaletteWirdZurFarbmaske(): void
    {
        self::assertStringContainsString('/Mask [0 0 0 0 0 0]', BildAlsPdf::seite(self::fixture('png/rgb-farbschluessel.png'), 'image/png'));
        self::assertStringContainsString('/Mask [3 3]', BildAlsPdf::seite(self::fixture('png/grau-farbschluessel.png'), 'image/png'));
    }

    public function testKaputtesBildWirdAbgelehnt(): void
    {
        $this->expectException(BildNichtLesbar::class);

        BildAlsPdf::seite("\x89PNG\r\n\x1A\nnur der Anfang", 'image/png');
    }

    public function testKaputtesJpgWirdAbgelehnt(): void
    {
        $this->expectException(BildNichtLesbar::class);

        BildAlsPdf::seite("\xFF\xD8\xFFkein JPG", 'image/jpeg');
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }

    private static function pixel(string $datei): string
    {
        return PngBild::lesen(self::fixture($datei))->pixel();
    }

    /**
     * Die entpackten Daten des Streams im Objekt mit der Nummer (BildAlsPdf schreibt sie mit FlateDecode).
     */
    private static function streamDaten(string $pdf, int $objekt): string
    {
        self::assertSame(1, preg_match('~\n'.$objekt.' 0 obj\n<<.*?/Length (\d+) >>\nstream\n~s', $pdf, $treffer, \PREG_OFFSET_CAPTURE));
        $start = $treffer[0][1] + \strlen($treffer[0][0]);
        $daten = gzuncompress(substr($pdf, $start, (int) $treffer[1][0]));
        self::assertIsString($daten);

        return $daten;
    }

    /**
     * @param list<string> $argumente
     *
     * @return array{int, string}
     */
    private static function qpdf(array $argumente, string $pdf): array
    {
        // Mit Endung .pdf: Auf dem Ubuntu-Runner der CI scheitert qpdf an Dateien ohne sie mit „Permission denied“
        // (vermutlich sein AppArmor-Profil); Qpdf selbst benennt seine Dateien ebenso.
        $pfad = sys_get_temp_dir().'/bild-pdf-'.bin2hex(random_bytes(6)).'.pdf';
        file_put_contents($pfad, $pdf);
        try {
            $prozess = new Process(['qpdf', ...$argumente, $pfad]);
            $prozess->run();

            return [(int) $prozess->getExitCode(), $prozess->getOutput().$prozess->getErrorOutput()];
        } finally {
            unlink($pfad);
        }
    }
}
