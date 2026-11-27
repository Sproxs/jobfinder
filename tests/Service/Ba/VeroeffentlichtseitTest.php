<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\Veroeffentlichtseit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VeroeffentlichtseitTest extends TestCase
{
    public function testOhneErfolgreichenLaufGiltDerStartwert(): void
    {
        self::assertSame(14, Veroeffentlichtseit::berechnen(null, new \DateTimeImmutable('2026-11-25 10:00:00'), 14));
        self::assertSame(30, Veroeffentlichtseit::berechnen(null, new \DateTimeImmutable('2026-11-25 10:00:00'), 30));
    }

    /**
     * Tage seit dem letzten erfolgreichen Lauf + 1, gezählt in Kalendertagen.
     */
    #[DataProvider('laeufe')]
    public function testTageSeitDemLetztenErfolgreichenLaufPlusEins(string $letzterErfolg, string $jetzt, int $erwartet): void
    {
        self::assertSame($erwartet, Veroeffentlichtseit::berechnen(new \DateTimeImmutable($letzterErfolg), new \DateTimeImmutable($jetzt), 14));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function laeufe(): iterable
    {
        yield 'vor 4 Stunden, am selben Tag' => ['2026-11-25 06:00:00', '2026-11-25 10:00:00', 1];
        yield 'gestern spät, heute früh' => ['2026-11-24 23:30:00', '2026-11-25 00:15:00', 2];
        yield 'gestern, mehr als 24 Stunden her' => ['2026-11-24 08:00:00', '2026-11-25 10:00:00', 2];
        yield 'vor einer Woche' => ['2026-11-18 10:00:00', '2026-11-25 09:00:00', 8];
        yield 'über den Monatswechsel' => ['2026-10-30 22:00:00', '2026-11-02 01:00:00', 4];
        yield 'über die Zeitumstellung' => ['2026-10-24 12:00:00', '2026-10-26 12:00:00', 3];
    }

    public function testEinLaufMitZeitpunktInDerZukunftZaehltWieHeute(): void
    {
        self::assertSame(1, Veroeffentlichtseit::berechnen(new \DateTimeImmutable('2026-11-26 10:00:00'), new \DateTimeImmutable('2026-11-25 10:00:00'), 14));
    }

    public function testDerStartwertMussMindestensEinTagSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Veroeffentlichtseit::berechnen(null, new \DateTimeImmutable(), 0);
    }
}
