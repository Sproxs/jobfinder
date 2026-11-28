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
    public function testEineAbfrageProKeywordMitWohnortUndUmkreis(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(self::jobsuchender('München'), ['PHP', 'Symfony Entwickler'], 25),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('Symfony Entwickler', 'München', 25, false),
        ], $abfragen);
        self::assertSame(['was' => 'PHP', 'wo' => 'München', 'umkreis' => 25, 'angebotsart' => 1], $abfragen[0]->parameter());
    }

    public function testVermittlerAusschliessenWirdUebernommen(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(self::jobsuchender('München'), ['PHP'], 25, vermittlerAusschliessen: true),
        ]);

        self::assertEquals([new BaAbfrage('PHP', 'München', 25, true)], $abfragen);
        self::assertSame('false', $abfragen[0]->parameter()['zeitarbeit']);
        self::assertSame('false', $abfragen[0]->parameter()['pav']);
    }

    public function testNurRemoteFragtOhneWoUndUmkreisAb(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(self::jobsuchender('Berlin'), ['PHP'], null, RemoteModus::NurRemote),
        ]);

        self::assertEquals([BaAbfrage::deutschlandweit('PHP', false)], $abfragen);
        self::assertArrayNotHasKey('wo', $abfragen[0]->parameter());
        self::assertArrayNotHasKey('umkreis', $abfragen[0]->parameter());
    }

    /**
     * @return iterable<string, array{RemoteModus}>
     */
    public static function remoteModiMitUmkreis(): iterable
    {
        yield 'egal' => [RemoteModus::Egal];
        yield 'remote oder hybrid' => [RemoteModus::RemoteOderHybrid];
    }

    #[DataProvider('remoteModiMitUmkreis')]
    public function testAndereRemoteModiFragenMitWohnortUndUmkreisAb(RemoteModus $modus): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(self::jobsuchender('München'), ['PHP'], 25, $modus)]);

        self::assertEquals([new BaAbfrage('PHP', 'München', 25, false)], $abfragen);
    }

    /**
     * @return iterable<string, array{Jobsuchender}>
     */
    public static function ohneGefundenenWohnort(): iterable
    {
        yield 'kein Wohnort eingetragen' => [self::jobsuchender(null)];
        yield 'Wohnort nicht gefunden' => [self::jobsuchender('Xyzzy', gefunden: false)];
    }

    #[DataProvider('ohneGefundenenWohnort')]
    public function testOhneGefundenenWohnortFragenAlleSuchprofileDeutschlandweitAb(Jobsuchender $jobsuchender): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil($jobsuchender, ['PHP'], 25),
            self::suchprofil($jobsuchender, ['Go'], 50, RemoteModus::RemoteOderHybrid, vermittlerAusschliessen: true),
            self::suchprofil($jobsuchender, ['Rust'], null, RemoteModus::NurRemote),
        ]);

        self::assertEquals([
            BaAbfrage::deutschlandweit('PHP', false),
            BaAbfrage::deutschlandweit('Go', true),
            BaAbfrage::deutschlandweit('Rust', false),
        ], $abfragen);
    }

    public function testJedesSuchprofilNimmtDenWohnortSeinesJobsuchenden(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil(self::jobsuchender('München', 'a@example.org'), ['PHP'], 25),
            self::suchprofil(self::jobsuchender('Hamburg', 'b@example.org'), ['PHP'], 25),
            self::suchprofil(self::jobsuchender(null, 'c@example.org'), ['PHP'], 25),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('PHP', 'Hamburg', 25, false),
            BaAbfrage::deutschlandweit('PHP', false),
        ], $abfragen);
    }

    public function testSuchprofilOhneUmkreisUndNichtNurRemoteErgibtKeineAbfrage(): void
    {
        // Kann über das Formular nicht entstehen (Umkreis ist Pflicht), darf aber nicht deutschlandweit abfragen.
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(self::jobsuchender('München'), ['PHP'], null)]);

        self::assertSame([], $abfragen);
    }

    public function testInaktiveSuchprofileErgebenKeineAbfrage(): void
    {
        $abfragen = BaAbfragen::ausSuchprofilen([self::suchprofil(self::jobsuchender('München'), ['PHP'], 25, aktiv: false)]);

        self::assertSame([], $abfragen);
    }

    public function testIdentischeAbfragenWerdenZusammengelegt(): void
    {
        $anna = self::jobsuchender('München', 'a@example.org');
        $ben = self::jobsuchender('münchen', 'b@example.org');
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil($anna, ['PHP', 'Symfony'], 25),
            self::suchprofil($ben, ['php', 'Laravel'], 25),
            self::suchprofil($anna, ['PHP'], null, RemoteModus::NurRemote),
            self::suchprofil(self::jobsuchender(null, 'c@example.org'), ['PHP'], 30),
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
        $jobsuchender = self::jobsuchender('München');
        $abfragen = BaAbfragen::ausSuchprofilen([
            self::suchprofil($jobsuchender, ['PHP'], 25),
            self::suchprofil($jobsuchender, ['PHP'], 50),
            self::suchprofil($jobsuchender, ['PHP'], 25, vermittlerAusschliessen: true),
        ]);

        self::assertEquals([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('PHP', 'München', 50, false),
            new BaAbfrage('PHP', 'München', 25, true),
        ], $abfragen);
    }

    private static function jobsuchender(?string $wohnort, string $email = 'a@example.org', bool $gefunden = true): Jobsuchender
    {
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable('2026-11-25 10:00:00'));
        $jobsuchender->setWohnort($wohnort, $gefunden ? 48.1372 : null, $gefunden ? 11.5755 : null);

        return $jobsuchender;
    }

    /**
     * @param list<string> $keywords
     */
    private static function suchprofil(
        Jobsuchender $jobsuchender,
        array $keywords,
        ?int $umkreisKm,
        RemoteModus $remoteModus = RemoteModus::Egal,
        bool $vermittlerAusschliessen = false,
        bool $aktiv = true,
    ): Suchprofil {
        $am = new \DateTimeImmutable('2026-11-25 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;
        $angaben->vermittlerAusschliessen = $vermittlerAusschliessen;

        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        return $suchprofil;
    }
}
