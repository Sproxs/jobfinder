<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\Sichtung;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Trefferliste und Detailansicht zeigen dem Empfänger einer Mail das Arbeitsmodell aus ihr (#293), anderen das der
 * Stelle.
 */
final class ArbeitsmodellAusMailAnsichtTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-26 10:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::keinTreffer(), ['Münster' => Geocodierung::gefunden(51.9625101, 7.6251879)]));
    }

    public function testTrefferlisteUndDetailansichtZeigenDemEmpfaengerDasArbeitsmodellAusDerMail(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        foreach ([$anna, $ben] as $jobsuchender) {
            $this->suchprofilDirektAnlegen($jobsuchender);
        }
        $stelle = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: 'ba-1',
            firma: 'Good in Cart',
            titel: 'Junior Web Developer',
            orte: [new NormalisierterOrt('Münster', null, 51.9625101, 7.6251879)],
            beschreibung: 'PHP und Symfony',
            arbeitsmodell: Arbeitsmodell::HomeofficeMoeglich,
        ))->stelle();
        $postfach = new AlertPostfachAttrappe();
        self::getContainer()->set(AlertPostfach::class, $postfach);
        $postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, self::getContainer()->get(AlertAdressen::class)->adresseVon($anna), AlertMailFixturesTest::roh('linkedin', 'alert')));
        self::assertInstanceOf(QuellenLauf::class, self::getContainer()->get(AlertPostfachLauf::class)->lesen());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stelle = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => 'ba', 'externeId' => 'ba-1'])?->getStelle() ?? self::fail();
        $ben = $em->find(Jobsuchender::class, $ben->getId()) ?? self::fail();
        self::getContainer()->get(Sichten::class)->stelleSichtenFuer($ben, $stelle);
        $em->clear();

        $sichtungen = self::getContainer()->get(SichtungRepository::class)->findBy(['stelle' => $stelle->getId()]);
        self::assertCount(2, $sichtungen);
        foreach ($sichtungen as $sichtung) {
            self::assertTrue($sichtung->istTreffer());
        }
        $vonAnna = array_find($sichtungen, static fn (Sichtung $s): bool => $s->getJobsuchender()->getId() === $anna->getId()) ?? self::fail();
        $vonBen = array_find($sichtungen, static fn (Sichtung $s): bool => $s->getJobsuchender()->getId() === $ben->getId()) ?? self::fail();

        foreach ([[$anna, $vonAnna, 'remote'], [$ben, $vonBen, 'Homeoffice möglich']] as [$jobsuchender, $sichtung, $erwartet]) {
            $this->client->loginUser($em->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail());

            $crawler = $this->client->request('GET', '/?stand=alle');
            self::assertResponseIsSuccessful();
            self::assertSame($erwartet, $crawler->filter('#treffer-'.$sichtung->getId().' .treffer-arbeitsmodell')->text());

            $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
            self::assertResponseIsSuccessful();
            self::assertSame($erwartet, $crawler->filter('.detail-arbeitsmodell')->text());
        }

        // Der Filter der Trefferliste richtet sich nach demselben Arbeitsmodell.
        $this->client->loginUser($em->find(Jobsuchender::class, $anna->getId()) ?? self::fail());
        $crawler = $this->client->request('GET', '/?stand=alle&arbeitsmodell=remote');
        self::assertCount(1, $crawler->filter('#treffer-'.$vonAnna->getId()));
        $crawler = $this->client->request('GET', '/?stand=alle&arbeitsmodell=homeoffice_moeglich');
        self::assertCount(0, $crawler->filter('#treffer-'.$vonAnna->getId()));
        self::assertNotNull(self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => Anzeige::QUELLE_LINKEDIN]));
    }
}
