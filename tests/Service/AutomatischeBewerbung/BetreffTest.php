<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Service\AutomatischeBewerbung\Betreff;
use PHPUnit\Framework\TestCase;

/**
 * Betreff einer automatischen Bewerbung aus Stellentitel und Referenznummer (Konzept § 4.12, Festlegung 8, #302).
 */
final class BetreffTest extends TestCase
{
    public function testOhneReferenznummerNurDerStellentitel(): void
    {
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d)', Betreff::aus("PHP-Entwickler  \n(m/w/d)", '', 'Text'));
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d)', Betreff::aus('PHP-Entwickler (m/w/d)', null, null));
    }

    public function testMitReferenznummerAusDerAnzeige(): void
    {
        self::assertSame('Bewerbung als Entwickler, Referenznummer 2026-17', Betreff::aus('Entwickler', '2026-17', 'Bitte Kennziffer 2026-17 angeben.'));
    }

    public function testEineReferenznummerDieNichtInDerAnzeigeStehtZaehltNicht(): void
    {
        self::assertSame('Bewerbung als Entwickler', Betreff::aus('Entwickler', 'REF-999', 'Kennziffer 2026-17'));
    }

    public function testOhneZifferOderZuLangZaehltSieNicht(): void
    {
        self::assertNull(Betreff::referenznummer('keine', 'Referenz: keine'));
        $lang = str_repeat('1', Betreff::REFERENZNUMMER_HOECHSTLAENGE + 1);
        self::assertNull(Betreff::referenznummer($lang, $lang));
    }

    public function testGrossUndKleinschreibungUndLeerraumSindEgal(): void
    {
        self::assertSame('ab-12', Betreff::referenznummer(' ab-12 ', 'Stellen-ID AB-12'));
    }
}
