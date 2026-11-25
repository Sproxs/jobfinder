<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaAbfragen;
use App\Service\Suchprofil\SuchprofilAngaben;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BaAbfragenTest extends TestCase
{
    public function testEineAbfrageProKeywordMitOrtUndUmkreis(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(['PHP', 'Symfony Entwickler'], 'München', 25),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('Symfony Entwickler', 'München', 25, false),
        ], $abfragen);
    }

    public function testVermittlerAusschliessenWirdUebernommen(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(['PHP'], 'München', 25, vermittlerAusschliessen: true),
        ]);

        self::assertEquals([new BaAbfrage('PHP', 'München', 25, true)], $abfragen);
        self::assertSame('false', $abfragen[0]->parameter()['zeitarbeit']);
        self::assertSame('false', $abfragen[0]->parameter()['pav']);
    }

    public function testNurRemoteFragtDeutschlandweitAbAuchMitOrt(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(['PHP'], null, null, RemoteModus::NurRemote),
            self::suchprofil(['Go'], 'Berlin', 30, RemoteModus::NurRemote),
        ]);

        self::assertEquals([
            BaAbfrage::deutschlandweit('PHP', false),
            BaAbfrage::deutschlandweit('Go', false),
        ], $abfragen);
    }

    /**
     * @return iterable<string, array{RemoteModus}>
     */
    public static function remoteModiMitOrt(): iterable
    {
        yield 'egal' => [RemoteModus::Egal];
        yield 'remote oder hybrid' => [RemoteModus::RemoteOderHybrid];
        yield 'vor Ort okay' => [RemoteModus::VorOrtOkay];
    }

    #[DataProvider('remoteModiMitOrt')]
    public function testAndereRemoteModiFragenNurMitOrtAb(RemoteModus $modus): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(['PHP'], 'München', 25, $modus)]);

        self::assertEquals([new BaAbfrage('PHP', 'München', 25, false)], $abfragen);
    }

    public function testSuchprofilOhneOrtUndNichtNurRemoteErgibtKeineAbfrage(): void
    {
        // Kann über das Formular nicht entstehen (Ort ist Pflicht), darf aber nicht deutschlandweit abfragen.
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(['PHP'], null, null, RemoteModus::Egal)]);

        self::assertSame([], $abfragen);
    }

    public function testInaktiveSuchprofileErgebenKeineAbfrage(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(['PHP'], 'München', 25, aktiv: false)]);

        self::assertSame([], $abfragen);
    }

    public function testIdentischeAbfragenWerdenZusammengelegt(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(['PHP', 'Symfony'], 'München', 25, jobsuchender: 'a@example.org'),
            self::suchprofil(['php', 'Laravel'], 'münchen', 25, jobsuchender: 'b@example.org'),
            self::suchprofil(['PHP'], null, null, RemoteModus::NurRemote, jobsuchender: 'a@example.org'),
            self::suchprofil(['PHP'], 'Berlin', 30, RemoteModus::NurRemote, jobsuchender: 'b@example.org'),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('Symfony', 'München', 25, false),
            new BaAbfrage('Laravel', 'münchen', 25, false),
            BaAbfrage::deutschlandweit('PHP', false),
        ], $abfragen);
    }

    public function testUnterschiedlicherUmkreisOderVermittlerausschlussWirdNichtZusammengelegt(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(['PHP'], 'München', 25),
            self::suchprofil(['PHP'], 'München', 50),
            self::suchprofil(['PHP'], 'München', 25, vermittlerAusschliessen: true),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('PHP', 'München', 50, false),
            new BaAbfrage('PHP', 'München', 25, true),
        ], $abfragen);
    }

    /**
     * @param list<string> $keywords
     */
    private static function suchprofil(
        array $keywords,
        ?string $ort,
        ?int $umkreisKm,
        RemoteModus $remoteModus = RemoteModus::Egal,
        bool $vermittlerAusschliessen = false,
        bool $aktiv = true,
        string $jobsuchender = 'a@example.org',
    ): Suchprofil {
        $am = new \DateTimeImmutable('2026-11-25 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->ort = $ort;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;
        $angaben->vermittlerAusschliessen = $vermittlerAusschliessen;

        $suchprofil = new Suchprofil(new Jobsuchender($jobsuchender, $am), $am);
        $suchprofil->aendern($angaben, null, null, $am);

        return $suchprofil;
    }
}
