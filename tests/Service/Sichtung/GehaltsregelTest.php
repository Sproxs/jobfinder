<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Stelle;
use App\Service\Sichtung\Gehaltsregel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GehaltsregelTest extends TestCase
{
    public function testFestgehaltUnterDemMinimumScheitert(): void
    {
        self::assertSame('Gehalt 38.000 € unter Minimum 50.000 €', self::grund(50_000, 38_000, 38_000));
    }

    public function testFestgehaltGleichDemMinimumBesteht(): void
    {
        self::assertNull(self::grund(50_000, 50_000, 50_000));
    }

    public function testFestgehaltUeberDemMinimumBesteht(): void
    {
        self::assertNull(self::grund(50_000, 62_000, 62_000));
    }

    public function testBeiEinerSpanneZaehltDerObereWert(): void
    {
        self::assertNull(self::grund(50_000, 40_000, 55_000));
    }

    public function testSpanneMitOberemWertUnterDemMinimumScheitert(): void
    {
        self::assertSame('Gehalt 35.000–45.000 € unter Minimum 50.000 €', self::grund(50_000, 35_000, 45_000));
    }

    public function testHochgerechneterStundenlohnZaehlt(): void
    {
        self::assertSame(
            'Gehalt 31.200 € (hochgerechnet) unter Minimum 50.000 €',
            self::grund(50_000, 31_200, 31_200, true),
        );
    }

    public function testHochgerechneterStundenlohnUeberDemMinimumBesteht(): void
    {
        self::assertNull(self::grund(30_000, 31_200, 31_200, true));
    }

    public function testUnbekanntesGehaltLaesstDurch(): void
    {
        self::assertNull(self::grund(50_000, null, null));
    }

    public function testNurUntergrenzeLaesstDurch(): void
    {
        // „ab 40.000 €“: Der obere Wert ist offen, also liegt kein angegebenes Gehalt unter dem Minimum.
        self::assertNull(self::grund(50_000, 40_000, null));
    }

    public function testNurObergrenzeUnterDemMinimumScheitert(): void
    {
        self::assertSame('Gehalt bis 45.000 € unter Minimum 50.000 €', self::grund(50_000, null, 45_000));
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function ohneMindestgehalt(): iterable
    {
        yield 'leer' => [null];
        yield '0' => [0];
    }

    #[DataProvider('ohneMindestgehalt')]
    public function testOhneMindestgehaltBestehtJedeStelle(?int $mindestgehalt): void
    {
        self::assertNull(self::grund($mindestgehalt, 10_000, 10_000));
    }

    private static function grund(?int $mindestgehalt, ?int $min, ?int $max, bool $hochgerechnet = false): ?string
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->setGehalt($min, $max, $hochgerechnet);

        return (new Gehaltsregel())->grund($mindestgehalt, $stelle->fuerAlle());
    }
}
