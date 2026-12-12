<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Service\Status\Dauer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DauerTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function dauern(): iterable
    {
        yield 'null' => [0, '0 s'];
        yield 'Sekunden' => [59, '59 s'];
        yield 'volle Minute' => [60, '1 Min.'];
        yield 'Minuten, Sekunden fallen weg' => [20 * 60 + 59, '20 Min.'];
        yield 'volle Stunden' => [4 * 3600, '4 Std.'];
        yield 'Stunden und Minuten' => [2 * 3600 + 5 * 60, '2 Std. 5 Min.'];
        yield 'ein Tag' => [86400, '1 Tag'];
        yield 'Tage und Stunden' => [3 * 86400 + 2 * 3600 + 120, '3 Tage 2 Std.'];
        yield 'negativ zählt als null' => [-5, '0 s'];
    }

    #[DataProvider('dauern')]
    public function testLesbar(int $sekunden, string $erwartet): void
    {
        self::assertSame($erwartet, Dauer::lesbar($sekunden));
    }
}
