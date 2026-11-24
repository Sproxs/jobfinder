<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocodierung;
use App\Service\KandidatenprofilBearbeitung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class KandidatenprofilBearbeitungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private EntityManagerInterface $em;
    private KandidatenprofilRepository $repository;
    private GeocoderAttrappe $geocoder;
    private MockClock $uhr;
    private KandidatenprofilBearbeitung $bearbeitung;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(KandidatenprofilRepository::class);
        $this->geocoder = new GeocoderAttrappe();
        $this->uhr = new MockClock('2026-11-24 10:00:00');
        $this->bearbeitung = new KandidatenprofilBearbeitung($this->repository, $this->geocoder, $this->em, $this->uhr);
    }

    public function testOhneGespeichertesProfilGibtEsKeines(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        self::assertNull($this->bearbeitung->laden($jobsuchender));
        self::assertSame(0, $this->repository->count([]));
    }

    public function testSpeichertLebenslaufUndPrioritaeten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, 'Fachinformatiker, Symfony', 'Hybrid, Produktfirma', '');
        $this->em->clear();

        $profil = $this->repository->findOneBy(['jobsuchender' => $jobsuchender->getId()]);
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Fachinformatiker, Symfony', $profil->getLebenslauf());
        self::assertSame('Hybrid, Produktfirma', $profil->getPrioritaeten());
        self::assertSame('2026-11-24 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testZweitesSpeichernAendertDasselbeProfil(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, 'alt', 'alt', '');
        $this->uhr->modify('+1 hour');
        $this->bearbeitung->speichern($jobsuchender, 'neu', 'neu', '');
        $this->em->clear();

        self::assertSame(1, $this->repository->count([]));
        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('neu', $profil->getLebenslauf());
        self::assertSame('2026-11-24 11:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testGefundenerWohnortWirdMitKoordinatenGespeichert(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', '  Penzberg ');
        $this->em->clear();

        self::assertSame(['Penzberg'], $this->geocoder->anfragen);
        self::assertTrue($ergebnis?->istBekannt());
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertSame(47.7529, $gespeichert->getWohnortLat());
        self::assertSame(11.3766, $gespeichert->getWohnortLon());
        self::assertTrue($gespeichert->istWohnortBekannt());
    }

    public function testNichtGefundenerWohnortBehaeltDieEingabeOhneKoordinaten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', 'Xyzzy');
        $this->em->clear();

        self::assertFalse($ergebnis?->istBekannt());
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Xyzzy', $gespeichert->getWohnortLabel());
        self::assertNull($gespeichert->getWohnortLat());
        self::assertNull($gespeichert->getWohnortLon());
        self::assertFalse($gespeichert->istWohnortBekannt());
    }

    public function testTechnischerFehlerLaesstDenWohnortUnbekannt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->em->clear();

        self::assertTrue($ergebnis?->istFehler);
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertFalse($gespeichert->istWohnortBekannt());
    }

    public function testLeererWohnortLoeschtIhnOhneAnfrage(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->geocoder->anfragen = [];

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', '   ');
        $this->em->clear();

        self::assertNull($ergebnis);
        self::assertSame([], $this->geocoder->anfragen);
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertNull($gespeichert->getWohnortLabel());
        self::assertNull($gespeichert->getWohnortLat());
        self::assertNull($gespeichert->getWohnortLon());
    }

    public function testLebenslaufErsetzenLaesstPrioritaetenUndWohnortStehen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, 'alter Lebenslauf', 'Hybrid', 'Penzberg');
        $this->geocoder->anfragen = [];
        $this->uhr->modify('+1 hour');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf aus dem PDF');
        $this->em->clear();

        self::assertSame([], $this->geocoder->anfragen);
        self::assertSame(1, $this->repository->count([]));
        $gespeichert = $this->neuLaden($jobsuchender);
        $profil = $this->bearbeitung->laden($gespeichert);
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Lebenslauf aus dem PDF', $profil->getLebenslauf());
        self::assertSame('Hybrid', $profil->getPrioritaeten());
        self::assertSame('2026-11-24 11:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertSame(47.7529, $gespeichert->getWohnortLat());
    }

    public function testLebenslaufErsetzenLegtFehlendesProfilAn(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf aus dem PDF');
        $this->em->clear();

        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Lebenslauf aus dem PDF', $profil->getLebenslauf());
        self::assertSame('', $profil->getPrioritaeten());
    }

    private function neuLaden(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $geladen);

        return $geladen;
    }
}
