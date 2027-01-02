<?php

declare(strict_types=1);

namespace App\Tests\Service\Trefferliste;

use App\Service\Trefferliste\Passungsgruppe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gruppen der Seite „Stellen“ nach Score (#347, docs/design/regeln.md § 1, Entscheidung E12 des PO).
 */
final class PassungsgruppeTest extends TestCase
{
    /**
     * @return iterable<string, array{int|null, Passungsgruppe}>
     */
    public static function grenzwerte(): iterable
    {
        yield '100' => [100, Passungsgruppe::FastGanz];
        yield '85' => [85, Passungsgruppe::FastGanz];
        yield '84' => [84, Passungsgruppe::Gut];
        yield '75' => [75, Passungsgruppe::Gut];
        yield '74' => [74, Passungsgruppe::Teilweise];
        yield '0' => [0, Passungsgruppe::Teilweise];
        yield 'ohne Score' => [null, Passungsgruppe::NichtBewertet];
    }

    #[DataProvider('grenzwerte')]
    public function testScoreGehoertZuGenauEinerGruppe(?int $score, Passungsgruppe $gruppe): void
    {
        self::assertSame($gruppe, Passungsgruppe::zu($score));
    }

    public function testReihenfolgeUndTitel(): void
    {
        self::assertSame(
            ['Passt fast ganz', 'Passt gut', 'Passt teilweise', 'Noch nicht bewertet'],
            array_map(static fn (Passungsgruppe $gruppe): string => $gruppe->titel(), Passungsgruppe::cases()),
        );
    }
}
