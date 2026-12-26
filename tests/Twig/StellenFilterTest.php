<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\Stelle;
use App\Service\Bewertung\AngabenAusText;
use App\Twig\StellenFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StellenFilterTest extends TestCase
{
    /**
     * @return iterable<string, array{?int, ?int, bool, string}>
     */
    public static function gehaelter(): iterable
    {
        yield 'unbekannt' => [null, null, false, '–'];
        yield 'Festgehalt' => [55000, 55000, false, '55.000 €'];
        yield 'Spanne' => [50000, 60000, false, '50.000–60.000 €'];
        yield 'nur Untergrenze' => [50000, null, false, 'ab 50.000 €'];
        yield 'nur Obergrenze' => [null, 60000, false, 'bis 60.000 €'];
        yield 'hochgerechnet' => [31200, 31200, true, '31.200 € (hochgerechnet)'];
        yield 'Spanne hochgerechnet' => [31200, 41600, true, '31.200–41.600 € (hochgerechnet)'];
    }

    #[DataProvider('gehaelter')]
    public function testGehaltDerQuelle(?int $min, ?int $max, bool $hochgerechnet, string $erwartet): void
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-11-29 10:00:00'));
        $stelle->setGehalt($min, $max, $hochgerechnet);

        self::assertSame($erwartet, (new StellenFilter())->gehalt($stelle));
    }

    /**
     * @return iterable<string, array{?int, ?int, ?string}>
     */
    public static function gehaelterAusText(): iterable
    {
        yield 'keine Angabe' => [null, null, null];
        yield 'Festgehalt' => [55000, 55000, '55.000 € (aus Text)'];
        yield 'Spanne' => [55000, 65000, '55.000–65.000 € (aus Text)'];
        yield 'nur Untergrenze' => [50000, null, 'ab 50.000 € (aus Text)'];
        yield 'nur Obergrenze' => [null, 60000, 'bis 60.000 € (aus Text)'];
    }

    #[DataProvider('gehaelterAusText')]
    public function testGehaltAusText(?int $min, ?int $max, ?string $erwartet): void
    {
        self::assertSame($erwartet, (new StellenFilter())->gehaltAusText(new AngabenAusText($min, $max)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quellen(): iterable
    {
        yield 'BA' => ['ba', 'BA'];
        yield 'Arbeitnow' => ['arbeitnow', 'Arbeitnow'];
        yield 'manuell' => ['manuell', 'manuell'];
        yield 'LinkedIn' => ['linkedin', 'LinkedIn'];
        yield 'StepStone' => ['stepstone', 'StepStone'];
        yield 'Indeed' => ['indeed', 'Indeed'];
        yield 'unbekannte Quelle bleibt' => ['alert-mail', 'alert-mail'];
    }

    #[DataProvider('quellen')]
    public function testName(string $quelle, string $erwartet): void
    {
        self::assertSame($erwartet, (new StellenFilter())->quelle($quelle));
    }
}
