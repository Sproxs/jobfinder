<?php

declare(strict_types=1);

namespace App\Tests\Service\Adzuna;

use App\Service\Adzuna\AdzunaAbfrage;
use App\Service\Adzuna\AdzunaAbfragen;
use App\Service\Ba\BaAbfrage;
use PHPUnit\Framework\TestCase;

final class AdzunaAbfrageTest extends TestCase
{
    public function testMitWohnortFragtImUmkreisAbEineSeiteMit50ErgebnissenDerLetzten30Tage(): void
    {
        $abfrage = new AdzunaAbfrage('PHP', 'München', 25);

        self::assertSame([
            'what' => 'PHP',
            'where' => 'München',
            'distance' => 25,
            'max_days_old' => 30,
            'results_per_page' => 50,
        ], $abfrage->parameter());
        self::assertSame('„PHP“ in München (25 km)', $abfrage->bezeichnung());
    }

    public function testOhneWohnortFragtDeutschlandweitAb(): void
    {
        $abfrage = new AdzunaAbfrage('Go', null, null);

        self::assertSame(['what' => 'Go', 'max_days_old' => 30, 'results_per_page' => 50], $abfrage->parameter());
        self::assertSame('„Go“ deutschlandweit', $abfrage->bezeichnung());
    }

    public function testOrtUndUmkreisNurZusammen(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AdzunaAbfrage('PHP', 'München', null);
    }

    public function testAusBaAbfragenWieBeiDerBaZusammengelegtOhneVermittlerausschluss(): void
    {
        $abfragen = AdzunaAbfragen::ausBaAbfragen([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('php', 'münchen', 25, true),
            new BaAbfrage('PHP', 'München', 30, false),
            BaAbfrage::deutschlandweit('Go', true),
        ]);

        self::assertEquals([
            new AdzunaAbfrage('PHP', 'München', 25),
            new AdzunaAbfrage('PHP', 'München', 30),
            new AdzunaAbfrage('Go', null, null),
        ], $abfragen);
    }
}
