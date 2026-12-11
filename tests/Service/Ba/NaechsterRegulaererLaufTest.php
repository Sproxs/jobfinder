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
        yield 'ein Tag' => ['1 day', '2026-12-12 00:30:00', 'alle 24 Stunden'];
    }

    #[DataProvider('intervalle')]
    public function testNaechsterTerminImTakt(string $intervall, string $zeitpunkt, string $lesbar): void
    {
        $lauf = new NaechsterRegulaererLauf(new MockClock(new \DateTimeImmutable(self::JETZT)), $intervall);

        self::assertEquals(new \DateTimeImmutable($zeitpunkt), $lauf->zeitpunkt());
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
    }

    #[DataProvider('bezeichnungen')]
    public function testIntervallLesbar(int $sekunden, string $erwartet): void
    {
        self::assertSame($erwartet, NaechsterRegulaererLauf::intervallLesbar($sekunden));
    }
}
