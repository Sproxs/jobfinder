<?php

declare(strict_types=1);

namespace App\Tests\Service\Suchprofil;

use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Suchprofil\SuchprofilBearbeitung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

final class SuchprofilBearbeitungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private EntityManagerInterface $em;
    private SuchprofilRepository $repository;
    private MockClock $uhr;
    private SuchprofilBearbeitung $bearbeitung;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(SuchprofilRepository::class);
        $this->uhr = new MockClock('2026-11-24 10:00:00');
        $this->bearbeitung = new SuchprofilBearbeitung($this->em, $this->uhr, self::getContainer()->get(MessageBusInterface::class));
    }

    public function testAnlegenSpeichertAlleAngaben(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $angaben = self::angaben();
        $angaben->name = '  Symfony im Oberland ';
        $angaben->ausschlussKeywords = ['Senior', 'Lead'];
        $angaben->mindestgehalt = 52000;
        $angaben->vermittlerAusschliessen = true;
        $angaben->ausgeschlosseneFirmen = ['Muster GmbH'];
        $angaben->ausgeschlosseneBranchen = ['Zeitarbeit'];

        $this->bearbeitung->anlegen($jobsuchender, $angaben);
        $this->em->clear();

        $profil = $this->einziges();
        self::assertSame($jobsuchender->getId(), $profil->getJobsuchender()->getId());
        self::assertSame('Symfony im Oberland', $profil->getName());
        self::assertTrue($profil->istAktiv());
        self::assertSame(['Symfony', 'PHP Entwickler'], $profil->getKeywords());
        self::assertSame(['Senior', 'Lead'], $profil->getAusschlussKeywords());
        self::assertSame(30, $profil->getUmkreisKm());
        self::assertSame(RemoteModus::RemoteOderHybrid, $profil->getRemoteModus());
        self::assertSame(52000, $profil->getMindestgehalt());
        self::assertTrue($profil->istVermittlerAusschliessen());
        self::assertSame(['Muster GmbH'], $profil->getAusgeschlosseneFirmen());
        self::assertSame(['Zeitarbeit'], $profil->getAusgeschlosseneBranchen());
        self::assertSame('2026-11-24 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testNurRemoteSpeichertKeinenUmkreis(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $angaben = self::angaben();
        $angaben->remoteModus = RemoteModus::NurRemote;
        $angaben->umkreisKm = 50;

        $this->bearbeitung->anlegen($jobsuchender, $angaben);
        $this->em->clear();

        self::assertNull($this->einziges()->getUmkreisKm(), 'Bei „nur remote“ gibt es keinen Umkreis.');
    }

    public function testAendernSetztGeaendertAmUndUebernimmtAngaben(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben());

        $this->uhr->modify('+2 hours');
        $angaben = SuchprofilAngaben::aus($profil);
        $angaben->name = 'Shopware remote';
        $angaben->keywords = ['Shopware'];
        $angaben->remoteModus = RemoteModus::NurRemote;
        $this->bearbeitung->aendern($profil, $angaben);
        $this->em->clear();

        $profil = $this->einziges();
        self::assertSame('Shopware remote', $profil->getName());
        self::assertSame(['Shopware'], $profil->getKeywords());
        self::assertSame(RemoteModus::NurRemote, $profil->getRemoteModus());
        self::assertNull($profil->getUmkreisKm());
        self::assertSame('2026-11-24 12:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testUmschaltenAendertAktivUndGeaendertAm(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $profil = $this->bearbeitung->anlegen($jobsuchender, self::angaben());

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
        $erstes = $this->bearbeitung->anlegen($jobsuchender, self::angaben());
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
