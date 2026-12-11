<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\NaechsterRegulaererLauf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Voraussichtlicher Zeitpunkt des nächsten regulären BA-Laufs für „Erste Schritte“ auf der leeren Trefferliste:
 * Start des letzten regulären Laufs plus BA_LAUF_INTERVALL, so oft, bis er in der Zukunft liegt.
 */
final class NaechsterRegulaererLaufTest extends TestCase
{
    private const string JETZT = '2026-12-11 10:00:00';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function letzterStart(): iterable
    {
        yield 'vor einer Stunde' => ['2026-12-11 09:00:00', '2026-12-11 13:00:00'];
        yield 'vor genau einem Intervall' => ['2026-12-11 06:00:00', '2026-12-11 14:00:00'];
        yield 'verpasste Läufe ohne Protokoll' => ['2026-12-10 23:30:00', '2026-12-11 11:30:00'];
        yield 'mehrere Tage her' => ['2026-12-08 09:15:00', '2026-12-11 13:15:00'];
    }

    #[DataProvider('letzterStart')]
    public function testLetzterStartPlusIntervallBisInDieZukunft(string $letzterStart, string $erwartet): void
    {
        $naechster = NaechsterRegulaererLauf::berechnen(new \DateTimeImmutable($letzterStart), 4 * 3600, new \DateTimeImmutable(self::JETZT));

        self::assertEquals(new \DateTimeImmutable($erwartet), $naechster);
    }

    public function testOhneLetztenLaufUnbekannt(): void
    {
        self::assertNull(NaechsterRegulaererLauf::berechnen(null, 4 * 3600, new \DateTimeImmutable(self::JETZT)));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function intervalle(): iterable
    {
        yield 'Stunden' => ['4 hours', 4 * 3600];
        yield 'Minuten' => ['90 minutes', 90 * 60];
        yield 'zusammengesetzt' => ['3 hours 30 minutes', 3 * 3600 + 30 * 60];
    }

    #[DataProvider('intervalle')]
    public function testIntervallInSekunden(string $intervall, int $sekunden): void
    {
        self::assertSame($sekunden, NaechsterRegulaererLauf::sekunden($intervall));
    }

    public function testUngueltigesIntervall(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        NaechsterRegulaererLauf::sekunden('0 hours');
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function bezeichnungen(): iterable
    {
        yield 'eine Stunde' => [3600, 'jede Stunde'];
        yield 'Stunden' => [4 * 3600, 'alle 4 Stunden'];
        yield 'Minuten' => [90 * 60, 'alle 90 Minuten'];
    }

    #[DataProvider('bezeichnungen')]
    public function testIntervallLesbar(int $sekunden, string $erwartet): void
    {
        self::assertSame($erwartet, NaechsterRegulaererLauf::intervallLesbar($sekunden));
    }
}
