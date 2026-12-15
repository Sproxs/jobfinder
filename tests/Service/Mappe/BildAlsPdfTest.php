<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildAlsPdf;
use App\Service\Mappe\BildNichtLesbar;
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

    public function testInterlacedPngWirdAbgelehnt(): void
    {
        $this->expectException(BildNichtLesbar::class);

        BildAlsPdf::seite(self::fixture('interlaced.png'), 'image/png');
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
