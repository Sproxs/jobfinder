<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Service\Tagesmail\Tagesmailtermin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wann eine Tagesmail fällig ist (Konzept § 4.8, #260): Uhrzeit (7 Uhr in Europe/Berlin) erreicht, heute noch nicht
 * bearbeitet, eingeschaltet vor dem heutigen Termin. Eine verpasste Stunde wird am selben Tag nachgeholt.
 */
final class TagesmailterminTest extends TestCase
{
    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    private static function utc(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('UTC'));
    }

    public function testTerminIst7UhrInBerlinUndTagesbeginnMitternacht(): void
    {
        $termin = Tagesmailtermin::fuer(self::berlin('2026-12-25 13:12:00'));

        self::assertEquals(self::berlin('2026-12-25 07:00:00'), $termin->termin);
        self::assertEquals(self::berlin('2026-12-25 00:00:00'), $termin->tagesbeginn);
    }

    /**
     * @return iterable<string, array{\DateTimeImmutable, bool}>
     */
    public static function uhrzeiten(): iterable
    {
        // Winterzeit: 7 Uhr in Berlin = 6 Uhr UTC
        yield 'Winter 05:00 UTC = 06:00' => [self::utc('2026-12-25 05:00:00'), false];
        yield 'Winter 06:00 UTC = 07:00' => [self::utc('2026-12-25 06:00:00'), true];
        // Sommerzeit: 7 Uhr in Berlin = 5 Uhr UTC
        yield 'Sommer 04:00 UTC = 06:00' => [self::utc('2027-07-01 04:00:00'), false];
        yield 'Sommer 05:00 UTC = 07:00' => [self::utc('2027-07-01 05:00:00'), true];
        // Tage der Umstellung (28.03.2027 und 31.10.2027)
        yield 'Umstellung auf Sommerzeit 04:00 UTC = 06:00' => [self::utc('2027-03-28 04:00:00'), false];
        yield 'Umstellung auf Sommerzeit 05:00 UTC = 07:00' => [self::utc('2027-03-28 05:00:00'), true];
        yield 'Umstellung auf Winterzeit 05:00 UTC = 06:00' => [self::utc('2027-10-31 05:00:00'), false];
        yield 'Umstellung auf Winterzeit 06:00 UTC = 07:00' => [self::utc('2027-10-31 06:00:00'), true];
        yield 'kurz vor Mitternacht' => [self::berlin('2026-12-25 23:59:59'), true];
        yield 'kurz nach Mitternacht' => [self::berlin('2026-12-26 00:00:00'), false];
    }

    #[DataProvider('uhrzeiten')]
    public function testDieUhrzeitIstErreichtAb7UhrInBerlin(\DateTimeImmutable $jetzt, bool $erreicht): void
    {
        self::assertSame($erreicht, Tagesmailtermin::fuer($jetzt)->istErreicht($jetzt));
    }

    public function testTerminUndTagesbeginnRichtenSichNachBerlinAuchWennDieUhrUtcHat(): void
    {
        // 23:30 UTC am 25.12. ist in Berlin schon der 26.12., 00:30
        $termin = Tagesmailtermin::fuer(self::utc('2026-12-25 23:30:00'));

        self::assertEquals(self::berlin('2026-12-26 07:00:00'), $termin->termin);
        self::assertEquals(self::berlin('2026-12-26 00:00:00'), $termin->tagesbeginn);
    }

    public function testFaelligWennEingeschaltetVorDemTerminUndHeuteNochNichtBearbeitet(): void
    {
        $jetzt = self::berlin('2026-12-25 07:00:00');

        self::assertTrue(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-20 10:00:00'), null, $jetzt));
        self::assertTrue(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-20 10:00:00'), self::berlin('2026-12-24 07:00:00'), $jetzt));
        self::assertTrue(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-25 06:59:59'), null, $jetzt));
    }

    public function testAusgeschaltetNieFaellig(): void
    {
        $jetzt = self::berlin('2026-12-25 07:00:00');

        self::assertFalse(Tagesmailtermin::fuer($jetzt)->istFaellig(null, null, $jetzt));
    }

    public function testVorDerUhrzeitNichtFaellig(): void
    {
        $jetzt = self::berlin('2026-12-25 06:59:59');

        self::assertFalse(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-20 10:00:00'), null, $jetzt));
    }

    public function testHeuteSchonBearbeitetNichtFaellig(): void
    {
        $jetzt = self::berlin('2026-12-25 15:00:00');

        self::assertFalse(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-20 10:00:00'), self::berlin('2026-12-25 07:00:00'), $jetzt));
        // Auch ein Durchlauf kurz nach Mitternacht zählt für heute (etwa nach einer Änderung der Stunde, #261)
        self::assertFalse(Tagesmailtermin::fuer($jetzt)->istFaellig(self::berlin('2026-12-20 10:00:00'), self::berlin('2026-12-25 00:00:00'), $jetzt));
    }

    public function testEingeschaltetNachDemHeutigenTerminErstAmNaechstenTag(): void
    {
        $heute = self::berlin('2026-12-25 09:00:00');
        $eingeschaltet = self::berlin('2026-12-25 07:00:00');

        self::assertFalse(Tagesmailtermin::fuer($heute)->istFaellig($eingeschaltet, null, $heute));
        self::assertFalse(Tagesmailtermin::fuer($heute)->istFaellig(self::berlin('2026-12-25 08:30:00'), null, $heute));

        $morgen = self::berlin('2026-12-26 07:00:00');
        self::assertTrue(Tagesmailtermin::fuer($morgen)->istFaellig($eingeschaltet, null, $morgen));
    }

    /**
     * Lief der Scheduler um 7 Uhr nicht, holt ihn eine spätere Stunde desselben Tages nach.
     */
    public function testEineVerpassteStundeWirdAmSelbenTagNachgeholt(): void
    {
        $eingeschaltet = self::berlin('2026-12-20 10:00:00');
        $zuletzt = self::berlin('2026-12-24 07:00:00');

        foreach (['2026-12-25 08:00:00', '2026-12-25 13:00:00', '2026-12-25 23:00:00'] as $spaeter) {
            $jetzt = self::berlin($spaeter);
            self::assertTrue(Tagesmailtermin::fuer($jetzt)->istFaellig($eingeschaltet, $zuletzt, $jetzt), $spaeter);
        }
    }

    public function testZeitpunkteInAndererZeitzoneWerdenRichtigVerglichen(): void
    {
        // 05:30 UTC = 06:30 Berlin, also vor dem Termin am 25.12.
        $jetzt = self::utc('2026-12-25 06:00:00');

        self::assertTrue(Tagesmailtermin::fuer($jetzt)->istFaellig(self::utc('2026-12-25 05:30:00'), null, $jetzt));
        // 23:30 UTC am 24.12. = 00:30 Berlin am 25.12.: heute schon bearbeitet
        self::assertFalse(Tagesmailtermin::fuer($jetzt)->istFaellig(self::utc('2026-12-20 10:00:00'), self::utc('2026-12-24 23:30:00'), $jetzt));
    }
}
