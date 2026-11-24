<?php

declare(strict_types=1);

namespace App\Tests\Service\Suchprofil;

use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;
use App\Service\Geocoding\Geocodierung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Suchprofil\SuchprofilBearbeitung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class SuchprofilBearbeitungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private EntityManagerInterface $em;
    private SuchprofilRepository $repository;
    private GeocoderAttrappe $geocoder;
    private MockClock $uhr;
    private SuchprofilBearbeitung $bearbeitung;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(SuchprofilRepository::class);
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766));
        $this->uhr = new MockClock('2026-11-24 10:00:00');
        $this->bearbeitung = new SuchprofilBearbeitung($this->geocoder, $this->em, $this->uhr);
    }

    public function testAnlegenSpeichertAlleAngabenUndDenGeocodiertenOrt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $angaben = self::angaben();
        $angaben->name = '  Symfony im Oberland ';
        $angaben->ausschlussKeywords = ['Senior', 'Lead'];
        $angaben->mindestgehalt = 52000;
        $angaben->vermittlerAusschliessen = true;
        $angaben->ausgeschlosseneFirmen = ['Muster GmbH'];
        $angaben->ausgeschlosseneBranchen = ['Zeitarbeit'];

        $ergebnis = $this->bearbeitung->anlegen($jobsuchender, $angaben);
        $this->em->clear();

        self::assertTrue($ergebnis->suchprofil->istOrtBekannt());
        self::assertFalse($ergebnis->ortFehler);
        self::assertSame(['Penzberg'], $this->geocoder->anfragen);

        $profil = $this->einziges();
        self::assertSame($jobsuchender->getId(), $profil->getJobsuchender()->getId());
        self::assertSame('Symfony im Oberland', $profil->getName());
        self::assertTrue($profil->istAktiv());
        self::assertSame(['Symfony', 'PHP Entwickler'], $profil->getKeywords());
        self::assertSame(['Senior', 'Lead'], $profil->getAusschlussKeywords());
        self::assertSame('Penzberg', $profil->getOrtLabel());
        self::assertSame(47.7529, $profil->getOrtLat());
        self::assertSame(11.3766, $profil->getOrtLon());
        self::assertSame(30, $profil->getUmkreisKm());
        self::assertSame(RemoteModus::RemoteOderHybrid, $profil->getRemoteModus());
        self::assertSame(52000, $profil->getMindestgehalt());
        self::assertTrue($profil->istVermittlerAusschliessen());
        self::assertSame(['Muster GmbH'], $profil->getAusgeschlosseneFirmen());
        self::assertSame(['Zeitarbeit'], $profil->getAusgeschlosseneBranchen());
        self::assertSame('2026-11-24 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testNichtGefundenerOrtWirdOhneKoordinatenGespeichert(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $ergebnis = $this->bearbeitung->anlegen($jobsuchender, self::angaben());
        $this->em->clear();

        self::assertFalse($ergebnis->ortFehler);
        $profil = $this->einziges();
        self::assertSame('Penzberg', $profil->getOrtLabel());
        self::assertFalse($profil->istOrtBekannt());
        self::assertSame(30, $profil->getUmkreisKm());
    }

    public function testTechnischerFehlerBeimGeocodingWirdGemeldet(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $ergebnis = $this->bearbeitung->anlegen($jobsuchender, self::angaben());

        self::assertTrue($ergebnis->ortFehler);
        self::assertFalse($this->einziges()->istOrtBekannt());
    }

    public function testNurRemoteOhneOrtFragtDenGeocoderNicht(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $angaben = self::angaben();
        $angaben->remoteModus = RemoteModus::NurRemote;
        $angaben->ort = '';
        $angaben->umkreisKm = 50;

        $ergebnis = $this->bearbeitung->anlegen($jobsuchender, $angaben);
        $this->em->clear();

        self::assertFalse($ergebnis->ortFehler);
        self::assertSame([], $this->geocoder->anfragen);
        $profil = $this->einziges();
        self::assertNull($profil->getOrtLabel());
        self::assertNull($profil->getOrtLat());
        self::assertNull($profil->getUmkreisKm(), 'Ohne Ort gibt es keinen Umkreis.');
    }

    public function testAendernSetztGeaendertAmUndUebernimmtAngaben(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben())->suchprofil;

        $this->uhr->modify('+2 hours');
        $angaben = SuchprofilAngaben::aus($profil);
        $angaben->name = 'Shopware remote';
        $angaben->keywords = ['Shopware'];
        $angaben->remoteModus = RemoteModus::NurRemote;
        $angaben->ort = null;
        $this->bearbeitung->aendern($profil, $angaben);
        $this->em->clear();

        $profil = $this->einziges();
        self::assertSame('Shopware remote', $profil->getName());
        self::assertSame(['Shopware'], $profil->getKeywords());
        self::assertSame(RemoteModus::NurRemote, $profil->getRemoteModus());
        self::assertNull($profil->getOrtLabel());
        self::assertNull($profil->getUmkreisKm());
        self::assertSame('2026-11-24 12:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testUnveraenderterBekannterOrtWirdNichtNeuGeocodiert(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben())->suchprofil;
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $angaben = SuchprofilAngaben::aus($profil);
        $angaben->umkreisKm = 50;
        $ergebnis = $this->bearbeitung->aendern($profil, $angaben);

        self::assertFalse($ergebnis->ortFehler);
        self::assertSame(['Penzberg'], $this->geocoder->anfragen);
        self::assertSame(47.7529, $this->einziges()->getOrtLat());
    }

    public function testGeaenderterOrtWirdNeuGeocodiert(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben())->suchprofil;
        $this->geocoder->ergebnis = Geocodierung::gefunden(48.1372, 11.5755);

        $angaben = SuchprofilAngaben::aus($profil);
        $angaben->ort = 'München';
        $this->bearbeitung->aendern($profil, $angaben);

        self::assertSame(['Penzberg', 'München'], $this->geocoder->anfragen);
        self::assertSame(48.1372, $this->einziges()->getOrtLat());
    }

    public function testUmschaltenAendertAktivUndGeaendertAm(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben())->suchprofil;

        $this->uhr->modify('+1 day');
        $this->bearbeitung->umschalten($profil);
        $this->em->clear();

        $profil = $this->einziges();
        self::assertFalse($profil->istAktiv());
        self::assertSame('2026-11-25 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));

        $this->uhr->modify('+1 hour');
        $this->bearbeitung->umschalten($profil);
        $this->em->clear();

        $profil = $this->einziges();
        self::assertTrue($profil->istAktiv());
        self::assertSame('2026-11-25 11:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testLoeschenEntferntNurDiesesSuchprofil(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $erstes = $this->bearbeitung->anlegen($jobsuchender, self::angaben())->suchprofil;
        $zweites = self::angaben();
        $zweites->name = 'Zweites';
        $this->bearbeitung->anlegen($jobsuchender, $zweites);

        $this->bearbeitung->loeschen($erstes);
        $this->em->clear();

        self::assertSame('Zweites', $this->einziges()->getName());
    }

    private static function angaben(): SuchprofilAngaben
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Symfony im Oberland';
        $angaben->keywords = ['Symfony', 'PHP Entwickler'];
        $angaben->ort = 'Penzberg';
        $angaben->umkreisKm = 30;
        $angaben->remoteModus = RemoteModus::RemoteOderHybrid;

        return $angaben;
    }

    private function einziges(): Suchprofil
    {
        $profile = $this->repository->findAll();
        self::assertCount(1, $profile);

        return $profile[0];
    }
}
