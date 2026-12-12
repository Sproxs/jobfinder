<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\NaechsterRegulaererLauf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Zeitpunkt des nächsten regulären BA-Laufs für „Erste Schritte“ auf der leeren Trefferliste: der nächste Termin im
 * festen Takt des Schedulers (ab 00:30 Uhr alle BA_LAUF_INTERVALL), gerechnet mit demselben Trigger wie dort.
 */
final class NaechsterRegulaererLaufTest extends TestCase
{
    private const string JETZT = '2026-12-11 10:00:00';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function intervalle(): iterable
    {
        yield 'Standard' => ['4 hours', '2026-12-11 12:30:00', 'alle 4 Stunden'];
        yield 'ISO 8601' => ['PT4H', '2026-12-11 12:30:00', 'alle 4 Stunden'];
        yield 'Sekunden' => ['14400', '2026-12-11 12:30:00', 'alle 4 Stunden'];
        yield 'eine Stunde' => ['1 hour', '2026-12-11 10:30:00', 'jede Stunde'];
        // 00:30, 02:00, 03:30, 05:00, 06:30, 08:00, 09:30, 11:00
        yield 'Minuten' => ['90 minutes', '2026-12-11 11:00:00', 'alle 90 Minuten'];
        yield 'ein Tag' => ['1 day', '2026-12-12 00:30:00', 'jeden Tag'];
        // ISO 8601 rechnet der Scheduler wie Sekunden: P1D sind feste 24 Stunden
        yield 'ein Tag in ISO 8601' => ['P1D', '2026-12-12 00:30:00', 'alle 24 Stunden'];
    }

    #[DataProvider('intervalle')]
    public function testNaechsterTerminImTakt(string $intervall, string $zeitpunkt, string $lesbar): void
    {
        $lauf = new NaechsterRegulaererLauf(new MockClock(new \DateTimeImmutable(self::JETZT)), $intervall);

        self::assertEquals(new \DateTimeImmutable($zeitpunkt), $lauf->zeitpunkt());
        self::assertSame($lesbar, $lauf->intervall());
    }

    /**
     * Den lesbaren Takt liefert das konfigurierte Intervall, nicht der Abstand zweier Termine: Kalenderangaben wie
     * `1 day` oder `1 month` sind nicht immer gleich lang.
     *
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function takte(): iterable
    {
        // 29.03.2026: Umstellung auf Sommerzeit, der Tag hat nur 23 Stunden
        yield 'ein Tag über die Sommerzeit' => ['1 day', '2026-03-28 10:00:00', 'jeden Tag'];
        // 25.10.2026: Umstellung auf Winterzeit, der Tag hat 25 Stunden
        yield 'ein Tag über die Winterzeit' => ['1 day', '2026-10-24 10:00:00', 'jeden Tag'];
        yield 'zwei Tage' => ['2 days', self::JETZT, 'alle 2 Tage'];
        yield 'eine Woche' => ['1 week', self::JETZT, 'jede Woche'];
        yield 'zwei Wochen' => ['2 weeks', self::JETZT, 'alle 2 Wochen'];
        // Januar und Februar sind verschieden lang
        yield 'ein Monat' => ['1 month', self::JETZT, 'jeden Monat'];
        yield 'drei Monate' => ['3 months', self::JETZT, 'alle 3 Monate'];
        yield 'ein Jahr' => ['1 year', self::JETZT, 'jedes Jahr'];
        yield 'zwei Jahre' => ['2 years', self::JETZT, 'alle 2 Jahre'];
        yield 'Stunden und Minuten' => ['2 hours 30 minutes', self::JETZT, 'alle 150 Minuten'];
        yield '4 Stunden über die Sommerzeit' => ['4 hours', '2026-03-28 23:00:00', 'alle 4 Stunden'];
        // Gemischte Kalenderangaben bekommen keinen Text; Zeitpunkt und Hinweis stehen trotzdem da
        yield 'Tag und Stunden' => ['1 day 12 hours', self::JETZT, null];
    }

    #[DataProvider('takte')]
    public function testTaktAusDemKonfiguriertenIntervall(string $intervall, string $jetzt, ?string $lesbar): void
    {
        $lauf = new NaechsterRegulaererLauf(new MockClock(new \DateTimeImmutable($jetzt)), $intervall);

        self::assertNotNull($lauf->zeitpunkt());
        self::assertSame($lesbar, $lauf->intervall());
    }

    public function testGenauZumTerminGiltSchonDerNaechste(): void
    {
        $lauf = new NaechsterRegulaererLauf(new MockClock(new \DateTimeImmutable('2026-12-11 12:30:00')), '4 hours');

        self::assertEquals(new \DateTimeImmutable('2026-12-11 16:30:00'), $lauf->zeitpunkt());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unlesbar(): iterable
    {
        yield 'null Stunden' => ['0 hours'];
        yield 'null Sekunden' => ['0'];
        yield 'Unsinn' => ['alle vier Stunden'];
        yield 'kaputtes ISO 8601' => ['PT4X'];
        yield 'leer' => [''];
        yield 'rückwärts' => ['-1 day'];
    }

    /**
     * Ein Intervall, das der Scheduler nicht liest, zerstört die Trefferliste nicht; es fehlen nur Zeitpunkt und Takt.
     */
    #[DataProvider('unlesbar')]
    public function testUnlesbaresIntervallOhneZeitpunkt(string $intervall): void
    {
        $lauf = new NaechsterRegulaererLauf(new MockClock(new \DateTimeImmutable(self::JETZT)), $intervall);

        self::assertNull($lauf->zeitpunkt());
        self::assertNull($lauf->intervall());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function bezeichnungen(): iterable
    {
        yield 'eine Stunde' => [3600, 'jede Stunde'];
        yield 'Stunden' => [4 * 3600, 'alle 4 Stunden'];
        yield 'Minuten' => [90 * 60, 'alle 90 Minuten'];
        yield 'Sekunden' => [4 * 3600 + 1, 'alle 14401 Sekunden'];
        yield 'eine Minute' => [60, 'jede Minute'];
        yield 'eine Sekunde' => [1, 'jede Sekunde'];
        yield 'zwei Minuten' => [120, 'alle 2 Minuten'];
        yield 'zwei Sekunden' => [2, 'alle 2 Sekunden'];
    }

    #[DataProvider('bezeichnungen')]
    public function testIntervallLesbar(int $sekunden, string $erwartet): void
    {
        self::assertSame($erwartet, NaechsterRegulaererLauf::intervallLesbar($sekunden));
    }

    public function testTaktInSekundenFuerDenVergleichMitDerLaufzeit(): void
    {
        $uhr = new MockClock(new \DateTimeImmutable('2026-12-11 10:00:00'));

        self::assertSame(4 * 3600, (new NaechsterRegulaererLauf($uhr, '4 hours'))->taktSekunden());
        self::assertSame(1800, (new NaechsterRegulaererLauf($uhr, 'PT30M'))->taktSekunden());
        self::assertSame(86400, (new NaechsterRegulaererLauf($uhr, '1 day'))->taktSekunden());
        self::assertNull((new NaechsterRegulaererLauf($uhr, 'kein Intervall'))->taktSekunden());
    }
}
