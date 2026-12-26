<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\StepstoneMail;
use App\Service\Zuordnung\Normalisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Kennung einer Stelle aus einer Mail ohne feste Kennung (StepStone, Indeed; Konzept § 4.3, #252, #253).
 *
 * - **Indeed** (`kennungMitBereinigtemOrt()`): Derselbe Ort in anderer Schreibweise ergibt dieselbe Kennung, damit keine
 *   zweite Anzeige entsteht.
 * - **StepStone** (`kennung()`): bleibt, wie mit #252 eingeführt (Ort nur klein geschrieben), damit bestehende
 *   Anzeigen bei der nächsten Mail wiedergefunden werden.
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
    public function testIndeedDerselbeOrtInAndererSchreibweiseErgibtDieselbeKennung(string $ort, string $andererOrt): void
    {
        self::assertSame(
            AngabenAusMail::kennungMitBereinigtemOrt('Muster GmbH', 'PHP Entwickler (m/w/d)', $ort),
            AngabenAusMail::kennungMitBereinigtemOrt('Muster GmbH', 'PHP Entwickler (m/w/d)', $andererOrt),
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
    public function testIndeedVerschiedeneOrteErgebenVerschiedeneKennungen(string $ort, string $andererOrt): void
    {
        self::assertNotSame(
            AngabenAusMail::kennungMitBereinigtemOrt('Muster GmbH', 'PHP Entwickler (m/w/d)', $ort),
            AngabenAusMail::kennungMitBereinigtemOrt('Muster GmbH', 'PHP Entwickler (m/w/d)', $andererOrt),
        );
    }

    /**
     * Die Kennung von StepStone ist dieselbe wie vor #253: SHA-256 aus normalisierter Firma, normalisiertem Titel und
     * dem klein geschriebenen Ort, so wie StepStoneMail sie seit #252 berechnet hat.
     */
    public function testStepstoneKennungBleibtWieVorIndeed(): void
    {
        $normalisierung = new Normalisierung();
        foreach (['93049 Regensburg', 'Home Office', 'München, Berlin', '  Bad Tölz '] as $ort) {
            $wieVorIndeed = hash('sha256', implode("\n", [
                $normalisierung->firma('Muster GmbH'),
                $normalisierung->titel('PHP Entwickler (m/w/d)'),
                mb_strtolower($ort),
            ]));

            self::assertSame($wieVorIndeed, AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', $ort), $ort);
        }
    }

    public function testStepstoneUnterscheidetSchreibweisenDesOrtsWeiterhin(): void
    {
        self::assertNotSame(
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', '93049 Regensburg'),
            AngabenAusMail::kennung('Muster GmbH', 'PHP Entwickler (m/w/d)', 'Regensburg'),
        );
    }

    /**
     * Die Wirkung auf den Parser: StepstoneMail berechnet die externe ID mit der Kennung wie vor #253.
     */
    public function testStepstoneMailNutztDieKennungWieVorIndeed(): void
    {
        $text = "Neu\n\nPHP Entwickler (m/w/d)\nhttps://click.stepstone.de/f/a/anonym-1\nMuster GmbH\n93049 Regensburg\n";

        $stellen = StepstoneMail::stellen($text);

        self::assertCount(1, $stellen);
        $normalisierung = new Normalisierung();
        self::assertSame(
            hash('sha256', implode("\n", [$normalisierung->firma('Muster GmbH'), $normalisierung->titel('PHP Entwickler (m/w/d)'), '93049 regensburg'])),
            $stellen[0]->externeId,
        );
    }
}
