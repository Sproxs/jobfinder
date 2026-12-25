<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Service\Tagesmail\Tagesmailtermin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wann eine Tagesmail fällig ist (Konzept § 4.8, #260, #261): an einem gewählten Wochentag die gewählte Stunde
 * (Standard 7 Uhr, alle Tage, Europe/Berlin) erreicht, heute noch nicht bearbeitet, eingeschaltet vor dem heutigen
 * Termin. Eine verpasste Stunde wird am selben Tag nachgeholt.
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

    public function testGewaehlteStundeBestimmtDenTermin(): void
    {
        $termin = Tagesmailtermin::fuer(self::berlin('2026-12-25 13:12:00'), 18);

        self::assertEquals(self::berlin('2026-12-25 18:00:00'), $termin->termin);
        self::assertFalse($termin->istErreicht(self::berlin('2026-12-25 17:59:59')));
        self::assertTrue($termin->istErreicht(self::berlin('2026-12-25 18:00:00')));
        self::assertTrue(Tagesmailtermin::fuer(self::berlin('2026-12-25 00:00:00'), 0)->istErreicht(self::berlin('2026-12-25 00:00:00')));
        self::assertFalse(Tagesmailtermin::fuer(self::berlin('2026-12-25 22:59:59'), 23)->istErreicht(self::berlin('2026-12-25 22:59:59')));
    }

    /**
     * Am Tag der Umstellung auf Sommerzeit gibt es 2 Uhr nicht; der Termin ist dann 3 Uhr.
     */
    public function testStundeInDerUmstellungAufSommerzeit(): void
    {
        $termin = Tagesmailtermin::fuer(self::berlin('2027-03-28 12:00:00'), 2);

        self::assertEquals(self::utc('2027-03-28 01:00:00'), $termin->termin);
    }

    /**
     * Der 25.12.2026 ist ein Freitag (ISO-Wochentag 5).
     */
    public function testAnAbgewaehltenTagenNieFaellig(): void
    {
        $eingeschaltet = self::berlin('2026-12-20 10:00:00');
        $freitag = self::berlin('2026-12-25 07:00:00');
        $werktage = [1, 2, 3, 4];

        $termin = Tagesmailtermin::fuer($freitag, 7, $werktage);
        self::assertFalse($termin->istErreicht($freitag));
        self::assertFalse($termin->istFaellig($eingeschaltet, null, $freitag));
        self::assertFalse($termin->istFaellig($eingeschaltet, null, self::berlin('2026-12-25 23:00:00')));

        self::assertTrue(Tagesmailtermin::fuer($freitag, 7, [5])->istFaellig($eingeschaltet, null, $freitag));
        $montag = self::berlin('2026-12-28 07:00:00');
        self::assertTrue(Tagesmailtermin::fuer($montag, 7, $werktage)->istFaellig($eingeschaltet, self::berlin('2026-12-24 07:00:00'), $montag));
    }

    /**
     * Wer nach dem heutigen Durchlauf eine spätere Stunde wählt, bekommt heute keine zweite Mail.
     */
    public function testNachDemHeutigenDurchlaufHilftEineAndereStundeNicht(): void
    {
        $eingeschaltet = self::berlin('2026-12-20 10:00:00');
        $durchlauf = self::berlin('2026-12-25 07:00:00');

        foreach ([8, 12, 23] as $stunde) {
            $jetzt = self::berlin(\sprintf('2026-12-25 %02d:00:00', $stunde));
            self::assertFalse(Tagesmailtermin::fuer($jetzt, $stunde)->istFaellig($eingeschaltet, $durchlauf, $jetzt), (string) $stunde);
        }
    }

    /**
     * @return iterable<string, array{string, int, list<int>, string}>
     */
    public static function naechsteTermine(): iterable
    {
        yield 'heute vor der Stunde' => ['2026-12-25 06:15:00', 7, [1, 2, 3, 4, 5, 6, 7], '2026-12-25 07:00:00'];
        yield 'genau zur Stunde erst morgen' => ['2026-12-25 07:00:00', 7, [1, 2, 3, 4, 5, 6, 7], '2026-12-26 07:00:00'];
        yield 'nach der Stunde morgen' => ['2026-12-25 09:30:00', 7, [1, 2, 3, 4, 5, 6, 7], '2026-12-26 07:00:00'];
        yield 'Freitag abends, nur Montag' => ['2026-12-25 20:00:00', 6, [1], '2026-12-28 06:00:00'];
        yield 'Freitag nach der Stunde, nur Freitag' => ['2026-12-25 09:30:00', 7, [5], '2027-01-01 07:00:00'];
        yield 'Freitag vor der Stunde, nur Freitag' => ['2026-12-25 06:00:00', 7, [5], '2026-12-25 07:00:00'];
    }

    /**
     * @param list<int> $wochentage
     */
    #[DataProvider('naechsteTermine')]
    public function testNaechsterTerminNachEinemZeitpunkt(string $zeitpunkt, int $stunde, array $wochentage, string $erwartet): void
    {
        self::assertEquals(self::berlin($erwartet), Tagesmailtermin::naechsterNach(self::berlin($zeitpunkt), $stunde, $wochentage));
    }

    /**
     * #263: Tag der nächsten Mail nach heute, für die Termine der Tagesmail (von heute bis zu diesem Tag).
     *
     * @return iterable<string, array{string, list<int>, string}>
     */
    public static function naechsteMailtage(): iterable
    {
        yield 'täglich: morgen' => ['2026-12-25 07:00:00', [1, 2, 3, 4, 5, 6, 7], '2026-12-26'];
        yield 'täglich, kurz vor Mitternacht: morgen' => ['2026-12-25 23:59:59', [1, 2, 3, 4, 5, 6, 7], '2026-12-26'];
        yield 'Mo–Fr am Freitag: Montag' => ['2026-12-25 07:00:00', [1, 2, 3, 4, 5], '2026-12-28'];
        yield 'Mo–Fr am Donnerstag: Freitag' => ['2026-12-24 07:00:00', [1, 2, 3, 4, 5], '2026-12-25'];
        yield 'nur Freitag am Freitag: in einer Woche' => ['2026-12-25 07:00:00', [5], '2027-01-01'];
        yield 'nur Montag am Freitag: Montag' => ['2026-12-25 07:00:00', [1], '2026-12-28'];
        yield 'UTC-Uhr am späten Abend zählt in Berlin schon morgen' => ['2026-12-25 23:30:00 UTC', [6], '2027-01-02'];
    }

    /**
     * @param list<int> $wochentage
     */
    #[DataProvider('naechsteMailtage')]
    public function testNaechsterMailtagNachHeute(string $jetzt, array $wochentage, string $erwartet): void
    {
        $tag = Tagesmailtermin::naechsterMailtag(str_ends_with($jetzt, 'UTC') ? new \DateTimeImmutable($jetzt) : self::berlin($jetzt), $wochentage);

        self::assertEquals(self::berlin($erwartet.' 00:00:00'), $tag);
        self::assertSame(Tagesmailtermin::ZEITZONE, $tag->getTimezone()->getName());
    }
}
