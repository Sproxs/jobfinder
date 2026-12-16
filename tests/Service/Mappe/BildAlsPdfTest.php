<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildAlsPdf;
use App\Service\Mappe\BildNichtLesbar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Ein Bild der Dokumentenablage wird für die Bewerbungsmappe zu einer PDF-Seite in A4 (#217, Konzept § 4.11), geschrieben
 * mit FPDF, PNGs vorher durch GD (ADR 0010). Geprüft wird das Ergebnis mit `qpdf --check`, wie es auch beim
 * Zusammenfügen liest; Masken liest qpdf entpackt aus.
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
        self::assertMatchesRegularExpression('~q 561\.26 0 0 841\.89 17\.01 0\.00 cm /I1 Do Q~', $pdf);
    }

    public function testQuerformatKommtAufEineA4SeiteImQuerformat(): void
    {
        // zeugnis.jpg ist 120 × 80 Pixel
        $pdf = BildAlsPdf::seite(self::fixture('zeugnis.jpg'), 'image/jpeg');

        self::assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $pdf);
        // Höhe begrenzt: 595,28 pt hoch, 892,92 pt breit wäre zu breit, also Breite begrenzt: 841,89 × 561,26
        self::assertMatchesRegularExpression('~q 841\.89 0 0 561\.26 0\.00 17\.01 cm /I1 Do Q~', $pdf);
    }

    public function testJpgKommtUnveraendertInDiePdf(): void
    {
        $jpg = self::fixture('zeugnis.jpg');

        $pdf = BildAlsPdf::seite($jpg, 'image/jpeg');

        self::assertStringContainsString('/Filter /DCTDecode', $pdf);
        self::assertStringContainsString($jpg, $pdf);
    }

    public function testTransparenzWirdAlsMaskeUebernommen(): void
    {
        $pdf = BildAlsPdf::seite(self::fixture('transparent.png'), 'image/png');

        self::assertStringContainsString('/SMask', $pdf);
    }

    public function testDeckendesPngBekommtKeineMaske(): void
    {
        self::assertStringNotContainsString('/SMask', BildAlsPdf::seite(self::fixture('zeugnis.png'), 'image/png'));
    }

    public function testInterlacedPngWirdUebernommen(): void
    {
        $pdf = BildAlsPdf::seite(self::fixture('png/adam7-rgb.png'), 'image/png');

        self::assertStringContainsString('/Width 13', $pdf);
        self::assertStringContainsString('/Height 11', $pdf);
        // Dieselben Pixel wie das Bild ohne Zeilensprung
        self::assertSame(self::bildDaten(BildAlsPdf::seite(self::fixture('png/flach-rgb.png'), 'image/png')), self::bildDaten($pdf));
    }

    public function testTransparenteFarbenEinerPaletteWerdenZurMaske(): void
    {
        $maske = self::maske(BildAlsPdf::seite(self::fixture('png/flach-palette4.png'), 'image/png'));

        // tRNS: Index 0 ganz durchsichtig, Index 1 halb, die übrigen deckend; Index = (x·3 + y) mod 5. GD hält Alpha
        // mit 7 Bit, halb durchsichtig liegt danach knapp neben 0x80.
        self::assertSame(13 * 11, \strlen($maske));
        for ($y = 0; $y < 11; ++$y) {
            for ($x = 0; $x < 13; ++$x) {
                $erwartet = [0, 0x80, 0xFF, 0xFF, 0xFF][($x * 3 + $y) % 5];
                self::assertEqualsWithDelta($erwartet, \ord($maske[$y * 13 + $x]), 2, \sprintf('Pixel %d/%d', $x, $y));
            }
        }
    }

    public function testTransparenteFarbeOhnePaletteWirdZurMaske(): void
    {
        foreach (['png/rgb-farbschluessel.png', 'png/grau-farbschluessel.png'] as $datei) {
            $maske = self::maske(BildAlsPdf::seite(self::fixture($datei), 'image/png'));
            self::assertStringContainsString("\x00", $maske, $datei);
            self::assertStringContainsString("\xFF", $maske, $datei);
        }
    }

    public function testGrosserScanInGraustufenWirdEineSeite(): void
    {
        // A4 mit 600 dpi in Graustufen (rund 35 Megapixel): FPDF übernimmt die gepackten Daten, GD kommt nicht dran
        $png = self::png(4961, 7016, 0, 8, \chr(0).str_repeat("\xF0", 4961));

        $pdf = BildAlsPdf::seite($png, 'image/png');

        self::assertStringContainsString('/Width 4961', $pdf);
        self::assertStringContainsString('/Height 7016', $pdf);
        self::assertStringContainsString('/ColorSpace /DeviceGray', $pdf);
        self::assertStringNotContainsString('/SMask', $pdf);
        [$code, $ausgabe] = self::qpdf(['--check'], $pdf);
        self::assertSame(0, $code, $ausgabe);
    }

    public function testGrossesPngInRgbWirdEineSeite(): void
    {
        $png = self::png(6000, 4000, 2, 8, \chr(0).str_repeat("\x10\x80\xF0", 6000));

        $pdf = BildAlsPdf::seite($png, 'image/png');

        self::assertStringContainsString('/Width 6000', $pdf);
        self::assertStringContainsString('/ColorSpace /DeviceRGB', $pdf);
    }

    public function testDeckendesPngMitBeschaedigtenBilddatenWirdAbgelehnt(): void
    {
        $png = self::png(20, 10, 0, 8, \chr(0).str_repeat("\x80", 20));
        // Ein Byte mitten in den gepackten Daten verfälscht: Die Prüfsumme von zlib stimmt nicht mehr
        $idat = strpos($png, 'IDAT');
        self::assertIsInt($idat);
        $png[$idat + 8] = \chr(\ord($png[$idat + 8]) ^ 0xFF);

        $this->expectException(BildNichtLesbar::class);
        $this->expectExceptionMessage('Das PNG ist beschädigt.');

        BildAlsPdf::seite($png, 'image/png');
    }

    public function testDeckendesPngMitZuWenigBilddatenWirdAbgelehnt(): void
    {
        // Der Kopf verspricht 11 Zeilen, die Daten reichen für 10
        $png = self::png(20, 10, 0, 8, \chr(0).str_repeat("\x80", 20));
        $png = substr_replace($png, pack('N', 11), 20, 4);
        $png = substr_replace($png, pack('N', crc32(substr($png, 12, 17))), 29, 4);

        $this->expectException(BildNichtLesbar::class);
        $this->expectExceptionMessage('Das PNG ist beschädigt.');

        BildAlsPdf::seite($png, 'image/png');
    }

    public function testDeckendesPngDasSichSehrStarkEntpacktWirdAbgelehntOhneEsGanzZuEntpacken(): void
    {
        // Der Kopf verspricht 10 × 10 Pixel, die Daten entpacken sich zu 64 MB
        $png = self::png(10, 10, 0, 8, str_repeat("\0", 1024 * 1024), 64);

        $this->expectException(BildNichtLesbar::class);
        $this->expectExceptionMessage('Das PNG ist beschädigt.');

        BildAlsPdf::seite($png, 'image/png');
    }

    public function testGrossesPngMitAlphakanalWirdFuerDieSeiteVerkleinert(): void
    {
        // 6000 × 4000 Pixel mit Alphakanal (24 Megapixel): GD muss es neu schreiben und verkleinert es dabei auf höchstens
        // 20 Megapixel im selben Seitenverhältnis (Antwort des PO vom 16.12.2026, Option C)
        $png = self::png(6000, 4000, 6, 8, "\0".str_repeat("\x10\x20\x30\x80", 6000));

        $pdf = BildAlsPdf::seite($png, 'image/png');

        [$code, $ausgabe] = self::qpdf(['--check'], $pdf);
        self::assertSame(0, $code, $ausgabe);
        self::assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $pdf);
        self::assertStringContainsString("/Width 5477\n/Height 3651", $pdf);
        self::assertLessThanOrEqual(BildAlsPdf::MAX_PIXEL, 5477 * 3651);
        // Die Transparenz bleibt erhalten
        $maske = self::maske($pdf);
        self::assertSame(5477 * 3651, \strlen($maske));
        self::assertEqualsWithDelta(0x80, \ord($maske[1000]), 2);
    }

    public function testGrossesPngMitTransparenterFarbeWirdVerkleinertUndBehaeltDieTransparenz(): void
    {
        // 6000 × 4000 Pixel in RGB, die linke Hälfte in der durchsichtigen Farbe (tRNS), die rechte deckend
        $zeile = "\0".str_repeat("\x11\x22\x33", 3000).str_repeat("\xAA\xBB\xCC", 3000);
        $png = self::png(6000, 4000, 2, 8, $zeile, trns: "\x00\x11\x00\x22\x00\x33");

        $pdf = BildAlsPdf::seite($png, 'image/png');

        [$code, $ausgabe] = self::qpdf(['--check'], $pdf);
        self::assertSame(0, $code, $ausgabe);
        self::assertStringContainsString("/Width 5477\n/Height 3651", $pdf);
        $maske = self::maske($pdf);
        self::assertSame(5477 * 3651, \strlen($maske));
        // Erste Zeile: links durchsichtig, rechts deckend
        self::assertSame("\x00", $maske[10]);
        self::assertSame("\xFF", $maske[5477 - 10]);
    }

    public function testPngMitZeilensprungUeberDerGrenzeWirdVerkleinert(): void
    {
        // 5000 × 4500 Pixel (22,5 Megapixel), deckend, aber mit Zeilensprung: das liest FPDF nicht, GD schreibt es neu
        $bild = imagecreatetruecolor(5000, 4500);
        self::assertNotFalse($bild);
        imageinterlace($bild, true);
        ob_start();
        imagepng($bild, null, 9);
        $png = (string) ob_get_clean();
        unset($bild);
        self::assertSame("\x01", $png[28], 'mit Zeilensprung');

        $pdf = BildAlsPdf::seite($png, 'image/png');

        // 22,5 Megapixel werden 4714 × 4242
        self::assertStringContainsString("/Width 4714\n/Height 4242", $pdf);
        self::assertStringNotContainsString('/SMask', $pdf);
    }

    public function testPngDasSichZuGrossEntpacktWirdMitHinweisAbgelehnt(): void
    {
        // Nur der Kopf eines PNG mit Alphakanal und 10000 × 10000 Pixeln: GD müsste es neu schreiben, bräuchte dafür
        // aber mehr Arbeitsspeicher, als eine Anfrage hat; GD kommt gar nicht erst dran
        $ihdr = 'IHDR'.pack('NN', 10000, 10000)."\x08\x06\x00\x00\x00";
        $png = "\x89PNG\r\n\x1A\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        $this->expectException(BildNichtLesbar::class);
        $this->expectExceptionMessage('zu groß');

        BildAlsPdf::seite($png, 'image/png');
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

    /**
     * Ein PNG ohne Zeilensprung, dessen Bilddaten aus $zeilen Wiederholungen von $zeile bestehen (Filterbyte am Anfang
     * jeder Zeile); stückweise gepackt, damit der Test die entpackten Daten nicht ganz im Speicher hält.
     *
     * @param int<0, 255> $farbtyp
     * @param int<0, 255> $bit
     */
    private static function png(int $breite, int $hoehe, int $farbtyp, int $bit, string $zeile, ?int $zeilen = null, ?string $trns = null): string
    {
        $kontext = deflate_init(\ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        self::assertNotFalse($kontext);
        $gepackt = '';
        for ($y = 0, $n = $zeilen ?? $hoehe; $y < $n; ++$y) {
            $gepackt .= deflate_add($kontext, $zeile, \ZLIB_NO_FLUSH);
        }
        $gepackt .= deflate_add($kontext, '', \ZLIB_FINISH);
        $chunk = static fn (string $typ, string $daten): string => pack('N', \strlen($daten)).$typ.$daten.pack('N', crc32($typ.$daten));

        return "\x89PNG\r\n\x1A\n"
            .$chunk('IHDR', pack('NN', $breite, $hoehe).\chr($bit).\chr($farbtyp)."\x00\x00\x00")
            .(null === $trns ? '' : $chunk('tRNS', $trns))
            .$chunk('IDAT', $gepackt)
            .$chunk('IEND', '');
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }

    /**
     * Die entpackten Daten des Bildes (FPDF: Objekt mit /Subtype /Image ohne /SMask-Rolle, das erste).
     */
    private static function bildDaten(string $pdf): string
    {
        if (1 !== preg_match('~\n(\d+) 0 obj\n<</Type /XObject\n/Subtype /Image~', $pdf, $treffer)) {
            self::fail('Kein Bild in der PDF');
        }

        return self::objektDaten($pdf, (int) $treffer[1]);
    }

    /**
     * Die entpackte Maske (SMask) des Bildes, ohne die Filterbytes am Zeilenanfang (qpdf wendet den Prädiktor an).
     */
    private static function maske(string $pdf): string
    {
        if (1 !== preg_match('~/SMask (\d+) 0 R~', $pdf, $treffer)) {
            self::fail('Keine Maske');
        }

        return self::objektDaten($pdf, (int) $treffer[1]);
    }

    private static function objektDaten(string $pdf, int $objekt): string
    {
        [$code, $daten] = self::qpdf(['--show-object='.$objekt, '--filtered-stream-data'], $pdf);
        self::assertSame(0, $code, $daten);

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
