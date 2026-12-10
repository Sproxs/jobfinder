<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Service\Llm\Kalendertag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tagesgrenzen des Tageslimits (Konzept § 4.6): Ein Kalendertag beginnt um 00:00 in Europe/Berlin.
 */
final class KalendertagTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function naechsteTage(): iterable
    {
        yield 'mittags' => ['2026-12-10 14:00:00', '2026-12-11 00:00:00'];
        yield 'kurz vor Mitternacht' => ['2026-12-10 23:59:59', '2026-12-11 00:00:00'];
        yield 'genau um Mitternacht' => ['2026-12-11 00:00:00', '2026-12-12 00:00:00'];
        yield 'Tag der Umstellung auf Sommerzeit' => ['2027-03-28 12:00:00', '2027-03-29 00:00:00'];
        yield 'Tag der Umstellung auf Winterzeit' => ['2026-10-25 12:00:00', '2026-10-26 00:00:00'];
    }

    #[DataProvider('naechsteTage')]
    public function testNaechsterBeginnIstMitternachtInBerlin(string $jetztInBerlin, string $erwartetInBerlin): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');

        $beginn = Kalendertag::naechsterBeginn(new \DateTimeImmutable($jetztInBerlin, $berlin));

        self::assertSame($erwartetInBerlin, $beginn->setTimezone($berlin)->format('Y-m-d H:i:s'));
    }

    public function testNaechsterBeginnGiltAuchFuerEineUhrInUtc(): void
    {
        // 23:30 UTC ist in Berlin schon der nächste Tag (00:30 MEZ)
        $beginn = Kalendertag::naechsterBeginn(new \DateTimeImmutable('2026-12-10 23:30:00', new \DateTimeZone('UTC')));

        self::assertSame('2026-12-11 23:00:00', $beginn->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }
}
