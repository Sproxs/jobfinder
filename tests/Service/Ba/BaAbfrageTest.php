<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaAbfrage;
use PHPUnit\Framework\TestCase;

final class BaAbfrageTest extends TestCase
{
    public function testAbfrageMitOrtFragtV6MitWasWoUmkreisUndAngebotsartAb(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);

        self::assertSame(
            ['was' => 'PHP', 'wo' => 'München', 'umkreis' => 25, 'angebotsart' => 1],
            $abfrage->parameter(),
        );
        self::assertFalse($abfrage->istDeutschlandweit());
    }

    public function testVermittlerAusschliessenSetztZeitarbeitUndPavAufFalse(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, true);

        self::assertSame(
            ['was' => 'PHP', 'wo' => 'München', 'umkreis' => 25, 'angebotsart' => 1, 'zeitarbeit' => 'false', 'pav' => 'false'],
            $abfrage->parameter(),
        );
    }

    public function testDeutschlandweiteAbfrageHatWederWoNochUmkreis(): void
    {
        $abfrage = BaAbfrage::deutschlandweit('Entwickler', false);

        self::assertSame(['was' => 'Entwickler', 'angebotsart' => 1], $abfrage->parameter());
        self::assertTrue($abfrage->istDeutschlandweit());
    }

    public function testVeroeffentlichtseitIstOptional(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, true);

        self::assertArrayNotHasKey('veroeffentlichtseit', $abfrage->parameter());
        self::assertArrayNotHasKey('veroeffentlichtseit', $abfrage->parameter(null));
        self::assertSame(
            ['was' => 'PHP', 'wo' => 'München', 'umkreis' => 25, 'angebotsart' => 1, 'zeitarbeit' => 'false', 'pav' => 'false', 'veroeffentlichtseit' => 3],
            $abfrage->parameter(3),
        );
    }

    public function testVeroeffentlichtseitMussPositivSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new BaAbfrage('PHP', 'München', 25, false))->parameter(0);
    }

    public function testOrtUndUmkreisGibtEsNurZusammen(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BaAbfrage('PHP', 'München', null, false);
    }

    public function testUmkreisMussPositivSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BaAbfrage('PHP', 'München', 0, false);
    }

    public function testWasDarfNichtLeerSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BaAbfrage(' ', null, null, false);
    }

    public function testSchluesselIgnoriertGrossUndKleinschreibung(): void
    {
        self::assertSame(
            (new BaAbfrage('PHP', 'München', 25, false))->schluessel(),
            (new BaAbfrage('php', 'MÜNCHEN', 25, false))->schluessel(),
        );
        self::assertNotSame(
            (new BaAbfrage('PHP', 'München', 25, false))->schluessel(),
            (new BaAbfrage('PHP', 'München', 50, false))->schluessel(),
        );
        self::assertNotSame(
            (new BaAbfrage('PHP', 'München', 25, false))->schluessel(),
            (new BaAbfrage('PHP', 'München', 25, true))->schluessel(),
        );
        self::assertNotSame(
            BaAbfrage::deutschlandweit('PHP', false)->schluessel(),
            (new BaAbfrage('PHP', 'München', 25, false))->schluessel(),
        );
    }

    public function testBezeichnungIstLesbar(): void
    {
        self::assertSame('„PHP“ in München (25 km)', (new BaAbfrage('PHP', 'München', 25, false))->bezeichnung());
        self::assertSame('„PHP“ deutschlandweit, ohne Vermittler', BaAbfrage::deutschlandweit('PHP', true)->bezeichnung());
    }
}
