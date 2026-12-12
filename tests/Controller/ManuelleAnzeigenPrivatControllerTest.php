<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\StelleHinzufuegen\StelleHinzufuegen;
use App\Service\StelleHinzufuegen\StellenAngaben;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Manuelle Anzeigen sind privat (ADR 0007, E6): Trefferliste, Detailansicht, Sichtungen und Testlauf zeigen einem
 * Jobsuchenden weder die manuellen Anzeigen anderer noch deren Angaben; wer sie hinzugefügt hat, sieht sie wie bisher.
 */
final class ManuelleAnzeigenPrivatControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string BA_URL = 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1000000001-S';
    private const string ANNAS_URL = 'https://example.org/annas-anzeige';

    private KernelBrowser $client;
    private Jobsuchender $anna;
    private Jobsuchender $ben;
    private int $stelleId;

    /**
     * Eine BA-Stelle in Penzberg, an der Anna eine manuelle Anzeige mit eigenem Ort, Text und Link hinzugefügt hat.
     * Ben hat die Stelle als Treffer (Keyword „PHP“).
     */
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-12 09:00:00', new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124)));

        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($this->ben, 'PHP');

        $ergebnis = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '10001-1000000001-S',
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            orte: [new NormalisierterOrt('Penzberg', '82377', 47.7529, 11.3766)],
            url: self::BA_URL,
        ));
        $this->stelleId = (int) $ergebnis->stelle()->getId();
        self::getContainer()->get(StelleHinzufuegen::class)->hinzufuegen($this->jobsuchender($this->anna), new StellenAngaben(
            'Muster',
            'PHP-Entwickler',
            ['München'],
            'Geheimer Text aus Annas Anzeige.',
            self::ANNAS_URL,
        ));
        self::getContainer()->get(Sichten::class)->stellenSichten([$this->stelleId]);
    }

    public function testTrefferlisteZeigtFremdeManuelleAnzeigenNicht(): void
    {
        $this->client->loginUser($this->jobsuchender($this->ben));

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$this->sichtungVon($this->ben)->getId());

        self::assertCount(1, $treffer);
        self::assertSame([['BA', self::BA_URL]], self::links($treffer->filter('.treffer-quellen a')));
        self::assertStringContainsString('Penzberg', $treffer->text());
        self::assertStringNotContainsString('München', $treffer->text());
        self::assertStringNotContainsString('weiterer', $treffer->text(), 'kein Hinweis auf einen zweiten Ort');
    }

    public function testDetailansichtZeigtFremdeManuelleAnzeigenUndIhreAngabenNicht(): void
    {
        $this->client->loginUser($this->jobsuchender($this->ben));

        $crawler = $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->ben)->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'PHP-Entwickler (m/w/d)');
        self::assertSame([['BA', self::BA_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertCount(1, $crawler->filter('.detail-anzeigen li'));
        $seite = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('manuell', $crawler->filter('.detail-anzeigen')->text());
        self::assertStringNotContainsString('Geheimer Text', $seite);
        self::assertStringNotContainsString(self::ANNAS_URL, $seite);
        self::assertStringNotContainsString('München', $crawler->filter('.detail-orte')->text());
        self::assertStringContainsString('Keine Beschreibung', $crawler->filter('.detail-beschreibung')->text());
    }

    public function testDerErstellerSiehtSeineManuelleAnzeigeInTrefferlisteUndDetailansicht(): void
    {
        $this->client->loginUser($this->jobsuchender($this->anna));
        $sichtung = $this->sichtungVon($this->anna);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['manuell', self::ANNAS_URL]], self::links($treffer->filter('.treffer-quellen a')));

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([['BA', self::BA_URL], ['manuell', self::ANNAS_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertStringContainsString('Geheimer Text aus Annas Anzeige.', $crawler->filter('.detail-beschreibung')->text());
        self::assertStringContainsString('Penzberg', $crawler->filter('.detail-orte')->text());
        self::assertStringContainsString('München', $crawler->filter('.detail-orte')->text());
    }

    public function testVerschwindetDieBaAnzeigeIstDerTrefferNurFuerDenErstellerNochAusgeschrieben(): void
    {
        $baAnzeige = $this->em()->getRepository(Anzeige::class)->findOneBy(['quelle' => 'ba']);
        self::assertNotNull($baAnzeige);
        self::getContainer()->get(VerschwundeneAnzeigen::class)->markieren([$baAnzeige]);

        $this->client->loginUser($this->jobsuchender($this->ben));
        $vonBen = $this->sichtungVon($this->ben);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#treffer-'.$vonBen->getId()), 'bei „Neu“ ausgeblendet wie jeder nicht mehr ausgeschriebene Treffer');
        $treffer = $this->client->request('GET', '/?nicht_mehr_ausgeschrieben=1')->filter('#treffer-'.$vonBen->getId());
        self::assertCount(1, $treffer, 'der Treffer bleibt');
        self::assertStringContainsString('nicht mehr ausgeschrieben', $treffer->filter('.treffer-etiketten')->text());
        self::assertCount(0, $treffer->filter('.treffer-quellen a'), 'kein Link zur manuellen Anzeige');
        $detail = $this->client->request('GET', '/treffer/'.$vonBen->getId());
        self::assertStringContainsString('nicht mehr ausgeschrieben seit', $detail->filter('.detail-kopf')->text());
        self::assertStringNotContainsString(self::ANNAS_URL, (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($this->jobsuchender($this->anna));
        $vonAnna = $this->sichtungVon($this->anna);
        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$vonAnna->getId());
        self::assertCount(1, $treffer, 'für Anna hält ihre Anzeige die Stelle ausgeschrieben');
        self::assertStringNotContainsString('nicht mehr ausgeschrieben', $treffer->filter('.treffer-etiketten')->text());
        self::assertSame([['manuell', self::ANNAS_URL]], self::links($treffer->filter('.treffer-quellen a')));
    }

    public function testSichtungenZeigenFremdeManuelleAnzeigenNicht(): void
    {
        // Carl scheitert an der Stelle; die gescheiterte Sichtung zeigt nur die BA-Anzeige
        $carl = $this->jobsuchendenAnlegen('carl@example.org');
        $this->suchprofilAnlegen($carl, 'Java');
        self::getContainer()->get(Sichten::class)->stellenSichten([$this->stelleId]);
        $this->client->loginUser($this->jobsuchender($carl));

        $sichtung = $this->client->request('GET', '/sichtungen')->filter('#sichtung-'.$this->sichtungVon($carl)->getId());

        self::assertCount(1, $sichtung);
        self::assertSame([['BA', self::BA_URL]], self::links($sichtung->filter('a[target="_blank"]')));
        self::assertStringNotContainsString('München', $sichtung->text());
    }

    /**
     * @return list<array{string, string}>
     */
    private static function links(Crawler $links): array
    {
        /** @var list<array{string, string}> $paare */
        $paare = $links->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]);

        return $paare;
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $keyword): void
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Nur '.$keyword;
        $angaben->keywords = [$keyword];
        $angaben->remoteModus = RemoteModus::Egal;
        $suchprofil = new Suchprofil($this->jobsuchender($jobsuchender), new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    /**
     * Der Jobsuchende, wie ihn der EntityManager gerade verwaltet (das Sichten leert ihn).
     */
    private function jobsuchender(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? throw new \LogicException('Jobsuchender fehlt.');
    }

    private function sichtungVon(Jobsuchender $jobsuchender): Sichtung
    {
        return $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender->getId(), 'stelle' => $this->stelleId])
            ?? throw new \LogicException('Sichtung fehlt.');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
