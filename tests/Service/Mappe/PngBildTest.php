<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Service\Mappe\BildNichtLesbar;
use App\Service\Mappe\PngBild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lesen eines PNG für die Bewerbungsmappe (#217, Konzept § 4.11): Jedes PNG, das die Dokumentenablage annimmt, wird
 * zu Pixeln, auch mit Zeilensprung (Adam7) und mit Tiefen unter 8 Bit.
 *
 * Die Fixtures unter `png/` sind 13 × 11 Pixel groß (ungerade, damit jeder Adam7-Durchgang Randfälle hat) und mit
 * pypng bzw. ImageMagick erzeugt: je ein Bild mit und ohne Zeilensprung, sonst gleich.
 */
final class PngBildTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/mappe/png/';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paare(): iterable
    {
        yield 'RGB, 8 Bit' => ['adam7-rgb.png', 'flach-rgb.png'];
        yield 'RGB, 8 Bit, mit PNG-Filtern' => ['adam7-rgb-gefiltert.png', 'flach-rgb.png'];
        yield 'RGBA, 16 Bit' => ['adam7-rgba16.png', 'flach-rgba16.png'];
        yield 'Grau, 2 Bit' => ['adam7-grau2.png', 'flach-grau2.png'];
        yield 'Palette, 4 Bit, mit tRNS' => ['adam7-palette4.png', 'flach-palette4.png'];
    }

    #[DataProvider('paare')]
    public function testZeilensprungErgibtDieselbenPixelWieOhne(string $mitZeilensprung, string $ohne): void
    {
        $adam7 = PngBild::lesen(self::fixture($mitZeilensprung));
        $flach = PngBild::lesen(self::fixture($ohne));

        self::assertTrue($adam7->zeilensprung);
        self::assertFalse($flach->zeilensprung);
        self::assertSame(bin2hex($flach->pixel()), bin2hex($adam7->pixel()));
    }

    public function testPixelRgb(): void
    {
        $pixel = PngBild::lesen(self::fixture('adam7-rgb.png'))->pixel();

        self::assertSame(13 * 11 * 3, \strlen($pixel));
        // Erzeugt mit (x·19 + y·7, x·5 + y·23, x·y·3) mod 256; Pixel x = 2, y = 3
        self::assertSame([59, 79, 18], array_values((array) unpack('C3', $pixel, (3 * 13 + 2) * 3)));
    }

    public function testPixelRgba16(): void
    {
        $png = PngBild::lesen(self::fixture('adam7-rgba16.png'));
        $pixel = $png->pixel();

        self::assertSame(16, $png->pixeltiefe());
        self::assertSame(13 * 11 * 8, \strlen($pixel));
        // (x·4999 + y·701, x·503 + y·2311, x·y·307, x·2000 + y·1100) mod 65536; Pixel x = 12, y = 10
        self::assertSame([(12 * 4999 + 7010) % 65536, (12 * 503 + 23110) % 65536, 36840, 35000], array_values((array) unpack('n4', $pixel, (10 * 13 + 12) * 8)));
    }

    public function testGrauUnter8BitWirdAuf8BitSkaliert(): void
    {
        $png = PngBild::lesen(self::fixture('adam7-grau2.png'));
        $pixel = $png->pixel();

        self::assertSame(8, $png->pixeltiefe());
        self::assertSame(13 * 11, \strlen($pixel));
        // (x + y) mod 4, auf 0–255 gestreckt: 0, 85, 170, 255
        self::assertSame([0, 85, 170, 255, 0], array_values((array) unpack('C5', $pixel)));
        self::assertSame(3 * 85, \ord($pixel[1 * 13 + 2]));
    }

    public function testPaletteUnter8BitErgibtJeEinenIndexJeByte(): void
    {
        $png = PngBild::lesen(self::fixture('adam7-palette4.png'));
        $pixel = $png->pixel();

        self::assertSame(13 * 11, \strlen($pixel));
        // (x·3 + y) mod 5
        self::assertSame([0, 3, 1, 4, 2], array_values((array) unpack('C5', $pixel)));
        self::assertSame("\x00\x80", $png->transparenz);
    }

    public function testFarbschluesselWirdGelesen(): void
    {
        self::assertSame("\x00\x00\x00\x00\x00\x00", PngBild::lesen(self::fixture('rgb-farbschluessel.png'))->transparenz);
        self::assertSame("\x00\x03", PngBild::lesen(self::fixture('grau-farbschluessel.png'))->transparenz);
        self::assertNull(PngBild::lesen(self::fixture('flach-rgb.png'))->transparenz);
    }

    public function testUnvollstaendigeBilddatenWerdenAbgelehnt(): void
    {
        $inhalt = self::fixture('adam7-rgb.png');
        // IDAT-Daten verkürzen, Längenangabe anpassen (CRC wird nicht geprüft)
        $position = strpos($inhalt, 'IDAT');
        self::assertIsInt($position);
        $kopf = unpack('Nlaenge', $inhalt, $position - 4);
        self::assertIsArray($kopf);
        self::assertIsInt($kopf['laenge']);
        $laenge = $kopf['laenge'];
        $kaputt = substr($inhalt, 0, $position - 4).pack('N', 20).'IDAT'.substr($inhalt, $position + 4, 20).substr($inhalt, $position + 4 + $laenge);

        $this->expectException(BildNichtLesbar::class);

        PngBild::lesen($kaputt)->pixel();
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }
}
