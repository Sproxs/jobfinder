<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Service\AutomatischeBewerbung\Versandzeit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Versandzeiten (Konzept § 4.12, #304): jeden Tag von 7 bis 22 Uhr in Europe/Berlin, 22:00 selbst nicht mehr; was
 * abends fertig wird, geht ab 7 Uhr raus.
 */
final class VersandzeitTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function zeiten(): iterable
    {
        yield '06:59 Berlin' => ['2026-12-30 06:59:59', 'Europe/Berlin', false];
        yield '07:00 Berlin' => ['2026-12-30 07:00:00', 'Europe/Berlin', true];
        yield 'Mittag Berlin' => ['2026-12-30 12:00:00', 'Europe/Berlin', true];
        yield '21:59 Berlin' => ['2026-12-30 21:59:59', 'Europe/Berlin', true];
        yield '22:00 Berlin' => ['2026-12-30 22:00:00', 'Europe/Berlin', false];
        yield 'Mitternacht Berlin' => ['2026-12-31 00:00:00', 'Europe/Berlin', false];
        yield 'Sonntag 08:00 Berlin' => ['2027-01-03 08:00:00', 'Europe/Berlin', true];
        // In UTC: 06:00 UTC ist im Winter 07:00 in Berlin, 21:00 UTC ist 22:00
        yield '06:00 UTC im Winter' => ['2026-12-30 06:00:00', 'UTC', true];
        yield '05:59 UTC im Winter' => ['2026-12-30 05:59:59', 'UTC', false];
        yield '21:00 UTC im Winter' => ['2026-12-30 21:00:00', 'UTC', false];
        // Im Sommer liegt Berlin zwei Stunden vor UTC
        yield '05:00 UTC im Sommer' => ['2027-07-01 05:00:00', 'UTC', true];
        yield '20:00 UTC im Sommer' => ['2027-07-01 20:00:00', 'UTC', false];
    }

    #[DataProvider('zeiten')]
    public function testVersandNurVon7Bis22UhrInBerlin(string $zeit, string $zeitzone, bool $erlaubt): void
    {
        self::assertSame($erlaubt, Versandzeit::erlaubt(new \DateTimeImmutable($zeit, new \DateTimeZone($zeitzone))));
    }

    public function testNaechsterBeginnIstDerNaechsteMorgenUm7(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');

        self::assertEquals(new \DateTimeImmutable('2026-12-31 07:00:00', $berlin), Versandzeit::naechsterBeginn(new \DateTimeImmutable('2026-12-30 22:00:00', $berlin)));
        self::assertEquals(new \DateTimeImmutable('2026-12-30 07:00:00', $berlin), Versandzeit::naechsterBeginn(new \DateTimeImmutable('2026-12-30 03:00:00', $berlin)));
        self::assertEquals(new \DateTimeImmutable('2026-12-30 12:00:00', $berlin), Versandzeit::naechsterBeginn(new \DateTimeImmutable('2026-12-30 12:00:00', $berlin)), 'innerhalb der Versandzeit: jetzt');
    }
}
