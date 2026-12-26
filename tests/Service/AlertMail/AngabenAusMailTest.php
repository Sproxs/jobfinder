<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\AngabenAusMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Kennung einer Stelle aus einer Mail ohne feste Kennung (StepStone, Indeed; Konzept § 4.3, #252, #253): Derselbe
 * Ort in anderer Schreibweise ergibt dieselbe Kennung, damit keine zweite Anzeige entsteht.
 */
final class AngabenAusMailTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function gleicheOrte(): iterable
    {
        yield 'mit und ohne PLZ' => ['93049 Regensburg', 'Regensburg'];
        yield 'Home Office und Homeoffice' => ['Home Office', 'Homeoffice'];
        yield 'Home-Office' => ['Home-Office', 'home office'];
        yield 'Groß/klein und Leerraum' => ['  Bad   Tölz ', 'bad tölz'];
        yield 'PLZ bei mehreren Orten' => ['80331 München, 10115 Berlin', 'München,Berlin'];
    }

    #[DataProvider('gleicheOrte')]
    public function testDerselbeOrtInAndererSchreibweiseErgibtDieselbeKennung(string $ort, string $andererOrt): void
    {
        self::assertSame(
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', $ort),
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', $andererOrt),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function verschiedeneOrte(): iterable
    {
        yield 'andere Stadt' => ['Regensburg', 'Hamburg'];
        yield 'andere reine PLZ' => ['80339', '80331'];
        yield 'reine PLZ und Ort' => ['80339', 'München'];
        yield 'weiterer Ort' => ['München', 'München, Berlin'];
    }

    #[DataProvider('verschiedeneOrte')]
    public function testVerschiedeneOrteErgebenVerschiedeneKennungen(string $ort, string $andererOrt): void
    {
        self::assertNotSame(
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', $ort),
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', $andererOrt),
        );
    }
}
