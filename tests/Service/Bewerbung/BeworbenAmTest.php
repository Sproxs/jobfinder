<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbung;

use App\Entity\Bewerbungsstand as S;
use App\Service\Bewerbung\BeworbenAm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * „Beworben am“ in der Tabelle der Bewerbungen (#329, F2, Konzept § 4.11): der Tag, an dem der Treffer zuletzt von
 * „Neu“ oder „Interessant“ zu einer laufenden Bewerbung wurde, sonst der erste Wechsel zu einer laufenden Bewerbung.
 */
final class BeworbenAmTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{?S, S, string}>, ?string}>
     */
    public static function faelle(): iterable
    {
        $start = [null, S::Neu, '2026-11-01 08:00'];

        yield 'direkt beworben' => [[$start, [S::Neu, S::Beworben, '2026-12-01 09:00']], '2026-12-01 09:00'];
        yield 'aus „Interessant“ beworben' => [[$start, [S::Neu, S::Interessant, '2026-11-20 09:00'], [S::Interessant, S::Beworben, '2026-12-01 09:00']], '2026-12-01 09:00'];
        yield 'versehentlich beworben, zurück auf „Neu“ und später wieder' => [[
            $start,
            [S::Neu, S::Beworben, '2026-11-02 09:00'],
            [S::Beworben, S::Neu, '2026-11-02 09:01'],
            [S::Neu, S::Beworben, '2026-12-03 10:00'],
        ], '2026-12-03 10:00'];
        yield 'Beworben → Gespräch → Beworben' => [[
            $start,
            [S::Neu, S::Beworben, '2026-12-01 09:00'],
            [S::Beworben, S::Gespraech, '2026-12-05 09:00'],
            [S::Gespraech, S::Beworben, '2026-12-08 09:00'],
        ], '2026-12-01 09:00'];
        yield 'ohne „Beworben“ direkt auf „Gespräch“' => [[$start, [S::Neu, S::Gespraech, '2026-12-04 09:00']], '2026-12-04 09:00'];
        yield 'Absage' => [[$start, [S::Neu, S::Beworben, '2026-12-01 09:00'], [S::Beworben, S::Absage, '2026-12-10 09:00']], '2026-12-01 09:00'];
        yield 'aus „Verworfen“ beworben, nie von „Neu“ oder „Interessant“: der erste Wechsel' => [[
            $start,
            [S::Neu, S::Verworfen, '2026-11-05 09:00'],
            [S::Verworfen, S::Angebot, '2026-11-06 09:00'],
            [S::Angebot, S::Absage, '2026-11-07 09:00'],
            [S::Absage, S::Beworben, '2026-11-08 09:00'],
        ], '2026-11-06 09:00'];
        yield 'nie laufend' => [[$start, [S::Neu, S::Verworfen, '2026-11-05 09:00']], null];
        yield 'ohne Verlauf' => [[], null];
    }

    /**
     * @param list<array{?S, S, string}> $verlauf
     */
    #[DataProvider('faelle')]
    public function testBeworbenAm(array $verlauf, ?string $erwartet): void
    {
        $wechsel = array_map(static fn (array $w): array => [$w[0], $w[1], new \DateTimeImmutable($w[2])], $verlauf);

        $am = BeworbenAm::aus($wechsel);

        self::assertSame($erwartet, $am?->format('Y-m-d H:i'));
    }

    public function testDieReihenfolgeDerEintraegeSpieltKeineRolle(): void
    {
        $wechsel = [
            [S::Neu, S::Beworben, new \DateTimeImmutable('2026-12-03 10:00')],
            [S::Beworben, S::Neu, new \DateTimeImmutable('2026-11-02 09:01')],
            [S::Neu, S::Beworben, new \DateTimeImmutable('2026-11-02 09:00')],
        ];

        self::assertSame('2026-12-03', BeworbenAm::aus($wechsel)?->format('Y-m-d'));
    }
}
