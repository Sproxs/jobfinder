<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\OrtAusMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Orte aus Mails (Konzept § 4.3, #251): wie LinkedIn sie nennt, zerlegt in Label und PLZ für StellenOrt und
 * Ortssuche; „Deutschland“ und „Home Office“ (#253) allein sind kein Ort.
 */
final class OrtAusMailTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function orte(): iterable
    {
        yield 'Ortsname' => ['München', 'München', null];
        yield 'mit Bundesland und Land' => ['München, Bayern, Deutschland', 'München, Bayern, Deutschland', null];
        yield 'reine PLZ' => ['80339', '80339', null];
        yield 'PLZ und Ort' => ['80331 München', 'München', '80331'];
        yield 'Leerraum' => ['  80331   München ', 'München', '80331'];
    }

    #[DataProvider('orte')]
    public function testZerlegtDenOrt(string $ort, string $label, ?string $plz): void
    {
        $zerlegt = OrtAusMail::zerlegen($ort);

        self::assertSame($label, $zerlegt->label);
        self::assertSame($plz, $zerlegt->plz);
        self::assertFalse(OrtAusMail::istUnbekannt($ort));
    }

    public function testNurDeutschlandIstKeinOrt(): void
    {
        self::assertTrue(OrtAusMail::istUnbekannt('Deutschland'));
        self::assertTrue(OrtAusMail::istUnbekannt(' deutschland '));
        self::assertFalse(OrtAusMail::istUnbekannt('Berlin, Deutschland'));
    }

    /**
     * Indeed nennt bei Stellen ohne Arbeitsort „Home Office“ (#253); das ist wie „Deutschland“ kein Ort.
     */
    public function testHomeOfficeIstKeinOrt(): void
    {
        self::assertTrue(OrtAusMail::istUnbekannt('Home Office'));
        self::assertTrue(OrtAusMail::istUnbekannt('home  office'));
        self::assertTrue(OrtAusMail::istUnbekannt('Homeoffice'));
        self::assertFalse(OrtAusMail::istUnbekannt('Home Office Berlin'));
    }
}
