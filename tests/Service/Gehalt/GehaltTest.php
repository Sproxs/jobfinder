<?php

declare(strict_types=1);

namespace App\Tests\Service\Gehalt;

use App\Service\Gehalt\Gehalt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GehaltTest extends TestCase
{
    public function testFestgehaltHatMinGleichMax(): void
    {
        $gehalt = new Gehalt(48000, 48000);

        self::assertSame(48000, $gehalt->min);
        self::assertSame(48000, $gehalt->max);
        self::assertFalse($gehalt->hochgerechnet);
    }

    public function testBeiEinerSpanneZaehltGegenDasMindestgehaltDerObereWert(): void
    {
        self::assertSame(50000, (new Gehalt(40000, 50000))->wertFuerMindestgehalt());
        self::assertSame(37440, (new Gehalt(33280, 37440, true))->wertFuerMindestgehalt());
    }

    #[DataProvider('ungueltig')]
    public function testLehntUngueltigeSpanneAb(int $min, int $max): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Gehalt($min, $max);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function ungueltig(): iterable
    {
        yield 'Minimum über Maximum' => [50000, 40000];
        yield 'null Euro' => [0, 0];
        yield 'negativ' => [-1, 40000];
    }
}
