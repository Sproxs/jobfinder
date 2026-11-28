<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Kriterium;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Testlauf;
use App\Service\Sichtung\TestlaufStelle;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TestlaufTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-11-28 10:00:00';

    /** Penzberg */
    private const float WOHNORT_LAT = 47.7529;
    private const float WOHNORT_LON = 11.3766;

    /**
     * Kernkriterium: Für dieselben Angaben liefern Testlauf und Sichtung dasselbe Ergebnis, Stelle für Stelle.
     */
    public function testTestlaufUndSichtungLiefernFuerDieselbenAngabenDasselbeErgebnis(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $stellen = $this->gemischteStellen();
        $angaben = self::angabenMitAllenKriterien();

        $testlauf = $this->stellenAusTestlauf($jobsuchender, $angaben);

        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::JETZT));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();
        self::getContainer()->get(Sichten::class)->alleSichten($jobsuchender);

        $sichtungen = $this->sichtungenNachStelle();
        $ausgeschrieben = array_filter($stellen, static fn (Stelle $stelle): bool => null === $stelle->getNichtMehrAusgeschriebenSeit());
        self::assertSame(array_map(static fn (Stelle $stelle): int => (int) $stelle->getId(), array_values($ausgeschrieben)), array_keys($testlauf));

        $mindestensEinerBestanden = false;
        $kriterienGesehen = [];
        foreach ($testlauf as $stelleId => $ergebnis) {
            $sichtung = $sichtungen[$stelleId];
            self::assertSame($sichtung->istTreffer(), $ergebnis->istDurchgekommen(), 'Stelle '.$ergebnis->titel);
            self::assertSame($sichtung->getEntfernungKm(), $ergebnis->entfernungKm, 'Stelle '.$ergebnis->titel);
            self::assertSame(
                $sichtung->istTreffer() ? [] : $sichtung->getFiltergruende()[0]['gruende'],
                $ergebnis->gruende(),
                'Stelle '.$ergebnis->titel,
            );
            $mindestensEinerBestanden = $mindestensEinerBestanden || $ergebnis->istDurchgekommen();
            foreach ($ergebnis->gescheitert as $gescheitert) {
                $kriterienGesehen[$gescheitert->kriterium->name] = true;
            }
        }

        self::assertTrue($mindestensEinerBestanden);
        self::assertEqualsCanonicalizing(array_map(static fn (Kriterium $k): string => $k->name, Kriterium::cases()), array_keys($kriterienGesehen), 'Die Testdaten decken jedes Kriterium ab.');
    }

    public function testFasstZusammenWasDurchkommtUndWoranDieAnderenScheitern(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $this->gemischteStellen();

        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, self::angabenMitAllenKriterien());

        self::assertSame(11, $ergebnis->geprueft);
        self::assertSame(2, $ergebnis->durchkommend);
        self::assertSame(9, $ergebnis->gescheitert());
        self::assertSame(
            [['PHP-Entwickler', 'Nah GmbH', 4], ['PHP-Entwickler (remote)', 'Fern AG', 549]],
            array_map(static fn (TestlaufStelle $s): array => [$s->titel, $s->firma, $s->entfernungKm], $ergebnis->durchkommende),
        );

        $gruppen = [];
        foreach ($ergebnis->kriterien() as $gruppe) {
            $gruppen[$gruppe->kriterium->bezeichnung()] = [$gruppe->anzahl, array_map(static fn (TestlaufStelle $s): string => $s->titel, $gruppe->beispiele)];
        }
        self::assertSame([
            'Ort' => [2, ['PHP-Entwickler in Hamburg', 'Senior Java-Entwickler in Hamburg']],
            'Keywords' => [3, ['Java-Entwickler', 'Senior Java-Entwickler in Hamburg', 'Java-Entwickler ohne Koordinaten']],
            'Ausschluss-Keywords' => [2, ['Senior PHP-Entwickler', 'Senior Java-Entwickler in Hamburg']],
            'Mindestgehalt' => [1, ['PHP-Entwickler mit wenig Gehalt']],
            'Vermittlerstelle' => [1, ['PHP-Entwickler über Vermittler']],
            'Ausgeschlossene Firmen' => [1, ['PHP-Entwickler bei Muster']],
            'Ausgeschlossene Branchen' => [1, ['PHP-Entwickler im Handel']],
        ], $gruppen);

        $beispiel = $ergebnis->kriterien()[0]->beispiele[0];
        self::assertSame(['652 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt'], $beispiel->gruendeZu(Kriterium::Ort));
    }

    public function testSpeichertNichts(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $stelle = $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40);
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::JETZT));
        $vorher = self::angabenMitAllenKriterien();
        $vorher->keywords = ['Java'];
        $suchprofil->aendern($vorher, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();
        self::getContainer()->get(Sichten::class)->alleSichten($jobsuchender);
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $jobsuchender);

        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, self::angabenMitAllenKriterien());
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(1, $ergebnis->durchkommend);
        self::assertSame(1, $this->em()->getRepository(Suchprofil::class)->count([]));
        self::assertSame(['Java'], $this->em()->find(Suchprofil::class, $suchprofil->getId())?->getKeywords());
        $sichtungen = $this->em()->getRepository(Sichtung::class)->findAll();
        self::assertCount(1, $sichtungen);
        self::assertFalse($sichtungen[0]->istTreffer());
        self::assertSame($stelle->getId(), $sichtungen[0]->getStelle()->getId());
    }

    public function testPrueftNurNochAusgeschriebeneStellenUndAuchFremdeSichtungenSindEgal(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40);
        $this->stelleAnlegen('PHP-Entwickler alt', 'Nah GmbH', lat: 47.79, lon: 11.40, ausgeschrieben: false);

        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, self::angabenMitAllenKriterien());

        self::assertSame(1, $ergebnis->geprueft);
        self::assertSame(['PHP-Entwickler'], array_map(static fn (TestlaufStelle $s): string => $s->titel, $ergebnis->durchkommende));
    }

    public function testInaktiveAngabenWerdenTrotzdemGeprueft(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40);
        $angaben = self::angabenMitAllenKriterien();
        $angaben->aktiv = false;

        self::assertSame(1, self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, $angaben)->durchkommend);
    }

    public function testOhneGefundenenWohnortEntfaelltDasOrtskriterium(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->stelleAnlegen('PHP-Entwickler in Hamburg', 'Fern AG', lat: 53.55, lon: 9.99);

        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, self::angabenMitAllenKriterien());

        self::assertSame(1, $ergebnis->durchkommend);
        self::assertNull($ergebnis->durchkommende[0]->entfernungKm);
    }

    public function testListenHabenEineFesteHoechstzahlDieZahlenStimmenTrotzdem(): void
    {
        $jobsuchender = $this->jobsuchenderMitWohnort();
        $anzahlDurch = Testlauf::MAX_DURCHKOMMENDE + 3;
        $anzahlGescheitert = Testlauf::MAX_BEISPIELE + 2;
        for ($i = 1; $i <= $anzahlDurch; ++$i) {
            // Je weiter weg, desto später in der Liste: die ersten MAX_DURCHKOMMENDE sind die nächsten.
            $this->stelleAnlegen('PHP '.$i, 'Nah GmbH', lat: 47.7529 + (($anzahlDurch - $i) * 0.005), lon: 11.3766, flush: false);
        }
        for ($i = 1; $i <= $anzahlGescheitert; ++$i) {
            $this->stelleAnlegen('Java '.$i, 'Nah GmbH', lat: 47.79, lon: 11.40, flush: false);
        }
        $this->em()->flush();

        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($jobsuchender, self::angabenMitAllenKriterien());

        self::assertSame($anzahlDurch, $ergebnis->durchkommend);
        self::assertCount(Testlauf::MAX_DURCHKOMMENDE, $ergebnis->durchkommende);
        self::assertSame('PHP '.$anzahlDurch, $ergebnis->durchkommende[0]->titel, 'Die nächstgelegene Stelle steht oben.');
        self::assertSame(3, $ergebnis->weitereDurchkommende());
        self::assertSame($anzahlGescheitert, $ergebnis->gescheitert());
        $gruppe = $ergebnis->kriterien()[0];
        self::assertSame(Kriterium::Keywords, $gruppe->kriterium);
        self::assertSame($anzahlGescheitert, $gruppe->anzahl);
        self::assertCount(Testlauf::MAX_BEISPIELE, $gruppe->beispiele);
    }

    public function testOhneStellenIstDasErgebnisLeer(): void
    {
        $ergebnis = self::getContainer()->get(Testlauf::class)->durchfuehren($this->jobsuchenderMitWohnort(), self::angabenMitAllenKriterien());

        self::assertSame([0, 0, 0], [$ergebnis->geprueft, $ergebnis->durchkommend, $ergebnis->gescheitert()]);
        self::assertSame([], $ergebnis->durchkommende);
        self::assertSame([], $ergebnis->kriterien());
    }

    /**
     * Elf noch ausgeschriebene Stellen, die zusammen jedes Kriterium abdecken, und eine nicht mehr
     * ausgeschriebene. Gegen self::angabenMitAllenKriterien() kommen genau zwei durch.
     *
     * @return list<Stelle>
     */
    private function gemischteStellen(): array
    {
        $stellen = [
            $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40, flush: false),
            $this->stelleAnlegen('PHP-Entwickler (remote)', 'Fern AG', lat: 52.52, lon: 13.40, arbeitsmodell: Arbeitsmodell::Remote, flush: false),
            $this->stelleAnlegen('PHP-Entwickler in Hamburg', 'Fern AG', lat: 53.55, lon: 9.99, flush: false),
            $this->stelleAnlegen('Java-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40, flush: false),
            $this->stelleAnlegen('Senior PHP-Entwickler', 'Nah GmbH', lat: 47.79, lon: 11.40, flush: false),
            $this->stelleAnlegen('PHP-Entwickler mit wenig Gehalt', 'Nah GmbH', lat: 47.79, lon: 11.40, gehalt: [30000, 40000], flush: false),
            $this->stelleAnlegen('PHP-Entwickler über Vermittler', 'Nah GmbH', lat: 47.79, lon: 11.40, vermittler: true, flush: false),
            $this->stelleAnlegen('PHP-Entwickler bei Muster', 'Muster GmbH', lat: 47.79, lon: 11.40, flush: false),
            $this->stelleAnlegen('PHP-Entwickler im Handel', 'Nah GmbH', lat: 47.79, lon: 11.40, branche: 'Handel', flush: false),
            $this->stelleAnlegen('Senior Java-Entwickler in Hamburg', 'Fern AG', lat: 53.55, lon: 9.99, flush: false),
            $this->stelleAnlegen('PHP-Entwickler alt', 'Nah GmbH', lat: 47.79, lon: 11.40, ausgeschrieben: false, flush: false),
            $this->stelleAnlegen('Java-Entwickler ohne Koordinaten', 'Irgendwo KG', flush: false),
        ];
        $this->em()->flush();

        return $stellen;
    }

    private static function angabenMitAllenKriterien(): SuchprofilAngaben
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'PHP im Oberland';
        $angaben->keywords = ['PHP'];
        $angaben->ausschlussKeywords = ['Senior'];
        $angaben->remoteModus = RemoteModus::Egal;
        $angaben->umkreisKm = 30;
        $angaben->mindestgehalt = 50000;
        $angaben->vermittlerAusschliessen = true;
        $angaben->ausgeschlosseneFirmen = ['Muster'];
        $angaben->ausgeschlosseneBranchen = ['Handel'];

        return $angaben;
    }

    /**
     * @return array<int, TestlaufStelle> nach Stellen-ID
     */
    private function stellenAusTestlauf(Jobsuchender $jobsuchender, SuchprofilAngaben $angaben): array
    {
        $ergebnisse = [];
        foreach (self::getContainer()->get(Testlauf::class)->stellenPruefen($jobsuchender, $angaben) as $ergebnis) {
            $ergebnisse[$ergebnis->stelleId] = $ergebnis;
        }

        return $ergebnisse;
    }

    /**
     * @return array<int, Sichtung>
     */
    private function sichtungenNachStelle(): array
    {
        $sichtungen = [];
        foreach (self::getContainer()->get(SichtungRepository::class)->findAll() as $sichtung) {
            $sichtungen[(int) $sichtung->getStelle()->getId()] = $sichtung;
        }

        return $sichtungen;
    }

    private function jobsuchenderMitWohnort(): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->wohnortSetzen($jobsuchender, 'Penzberg', self::WOHNORT_LAT, self::WOHNORT_LON);

        return $jobsuchender;
    }

    /**
     * @param array{int, int}|null $gehalt
     */
    private function stelleAnlegen(
        string $titel,
        string $firma,
        ?float $lat = null,
        ?float $lon = null,
        Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        ?array $gehalt = null,
        ?bool $vermittler = null,
        ?string $branche = null,
        bool $ausgeschrieben = true,
        bool $flush = true,
    ): Stelle {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable(self::JETZT));
        $stelle->ortHinzufuegen('Ort von '.$titel, null, $lat, $lon);
        $stelle->setArbeitsmodell($arbeitsmodell);
        $stelle->setIstVermittlerstelle($vermittler);
        $stelle->setBranche($branche);
        if (null !== $gehalt) {
            $stelle->setGehalt($gehalt[0], $gehalt[1]);
        }
        if (!$ausgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->persist($stelle);
        if ($flush) {
            $this->em()->flush();
        }

        return $stelle;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
