<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Service\Sichtung\Ausschlusslisten;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AusschlusslistenTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function gleicheFirmen(): iterable
    {
        yield 'gleich geschrieben' => ['Muster GmbH', 'Muster GmbH'];
        yield 'ohne Rechtsform' => ['Muster', 'Muster GmbH'];
        yield 'andere Rechtsform' => ['Muster AG', 'Muster GmbH & Co. KG'];
        yield 'ohne Groß/klein und Satzzeichen' => ['muster-software', 'Muster Software GmbH'];
    }

    #[DataProvider('gleicheFirmen')]
    public function testAusgeschlosseneFirmaTrifftNormalisiert(string $eintrag, string $firma): void
    {
        self::assertSame(
            \sprintf('Firma „%s“ ausgeschlossen', $eintrag),
            (new Ausschlusslisten())->firmengrund([$eintrag], self::stelle($firma)),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function andereFirmen(): iterable
    {
        yield 'Teil des Namens' => ['Muster', 'Muster Software GmbH'];
        yield 'längerer Eintrag' => ['Muster Software', 'Muster GmbH'];
        yield 'nur Rechtsform' => ['GmbH', 'Muster GmbH'];
    }

    #[DataProvider('andereFirmen')]
    public function testAndereFirmaBesteht(string $eintrag, string $firma): void
    {
        self::assertNull((new Ausschlusslisten())->firmengrund([$eintrag], self::stelle($firma)));
    }

    public function testNenntDenErstenTreffendenEintrag(): void
    {
        self::assertSame(
            'Firma „Muster AG“ ausgeschlossen',
            (new Ausschlusslisten())->firmengrund(['Andere GmbH', 'Muster AG', 'Muster'], self::stelle('Muster GmbH')),
        );
    }

    public function testOhneAusgeschlosseneFirmenBesteht(): void
    {
        self::assertNull((new Ausschlusslisten())->firmengrund([], self::stelle('Muster GmbH')));
    }

    public function testAusgeschlosseneBrancheTrifftOhneGrossKlein(): void
    {
        self::assertSame(
            'Branche „Personaldienstleistungen“ ausgeschlossen',
            (new Ausschlusslisten())->branchengrund(['Gastronomie', 'Personaldienstleistungen'], self::stelle('Muster GmbH', 'PERSONALDIENSTLEISTUNGEN')),
        );
    }

    public function testAusgeschlosseneBrancheIgnoriertUeberzaehligenLeerraum(): void
    {
        self::assertSame(
            'Branche „IT  und Telekommunikation “ ausgeschlossen',
            (new Ausschlusslisten())->branchengrund(['IT  und Telekommunikation '], self::stelle('Muster GmbH', 'IT und Telekommunikation')),
        );
    }

    public function testAndereBrancheBesteht(): void
    {
        self::assertNull((new Ausschlusslisten())->branchengrund(['Gastronomie'], self::stelle('Muster GmbH', 'Gastronomie und Hotellerie')));
    }

    public function testUnbekannteBrancheLaesstDurch(): void
    {
        self::assertNull((new Ausschlusslisten())->branchengrund(['Gastronomie'], self::stelle('Muster GmbH', null)));
    }

    private static function stelle(string $firma, ?string $branche = null): Stellenansicht
    {
        $stelle = new Stelle($firma, 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->setBranche($branche);

        return $stelle->fuerAlle();
    }
}
