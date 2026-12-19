<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Entity\Ortscache;
use App\Repository\OrtscacheRepository;
use App\Service\Geocoding\Drossel;
use App\Service\Geocoding\GecachterGeocoder;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Geocoding\NominatimGeocoder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GecachterGeocoderTest extends KernelTestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/nominatim/';

    private EntityManagerInterface $em;
    private OrtscacheRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->em->createQuery('DELETE FROM '.Ortscache::class)->execute();
        $this->repository = $this->em->getRepository(Ortscache::class);
    }

    public function testZweiterAufrufMitDerselbenAnfrageLoestKeinenHttpRequestAus(): void
    {
        $client = new MockHttpClient([MockResponse::fromFile(self::FIXTURES.'penzberg.json')]);
        $geocoder = $this->gecacht($this->nominatim($client));

        $erster = $geocoder->geocode('Penzberg');
        $this->em->clear();
        $zweiter = $geocoder->geocode('Penzberg');

        self::assertSame(1, $client->getRequestsCount());
        self::assertTrue($erster->istBekannt());
        self::assertEquals($erster, $zweiter);
    }

    public function testGleicheAnfrageInAndererSchreibweiseTrifftDenCache(): void
    {
        $client = new MockHttpClient([MockResponse::fromFile(self::FIXTURES.'penzberg.json')]);
        $geocoder = $this->gecacht($this->nominatim($client));

        $geocoder->geocode('Penzberg');
        $geocoder->geocode('  PENZBERG ');

        self::assertSame(1, $client->getRequestsCount());
    }

    public function testKeinTrefferWirdGecacht(): void
    {
        $client = new MockHttpClient([MockResponse::fromFile(self::FIXTURES.'kein-treffer.json')]);
        $geocoder = $this->gecacht($this->nominatim($client));

        $geocoder->geocode('Xyzzyqwertz Nirgendwo');
        $this->em->clear();
        $zweiter = $geocoder->geocode('Xyzzyqwertz Nirgendwo');

        self::assertSame(1, $client->getRequestsCount());
        self::assertFalse($zweiter->istBekannt());
    }

    public function testTechnischerFehlerWirdNichtGecacht(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            MockResponse::fromFile(self::FIXTURES.'penzberg.json'),
        ]);
        $geocoder = $this->gecacht($this->nominatim($client));

        $erster = $geocoder->geocode('Penzberg');
        $zweiter = $geocoder->geocode('Penzberg');

        self::assertSame(2, $client->getRequestsCount());
        self::assertEquals(Geocodierung::fehler(), $erster);
        self::assertTrue($zweiter->istBekannt());
        self::assertSame(1, $this->repository->count([]));
    }

    public function testCacheEintragHaeltAnfrageKoordinatenUndZeitpunkt(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $client = new MockHttpClient([MockResponse::fromFile(self::FIXTURES.'penzberg.json')]);
        $geocoder = new GecachterGeocoder($this->nominatim($client), $this->repository, $uhr);

        $ergebnis = $geocoder->geocode(' Penzberg ');
        $this->em->clear();

        $eintrag = $this->repository->find('penzberg');
        self::assertInstanceOf(Ortscache::class, $eintrag);
        self::assertSame('penzberg', $eintrag->getAnfrage());
        self::assertSame($ergebnis->lat, $eintrag->getLat());
        self::assertSame($ergebnis->lon, $eintrag->getLon());
        self::assertSame('2026-11-23 12:00:00', $eintrag->getAbgefragtAm()->format('Y-m-d H:i:s'));
    }

    public function testDerGeocoderImContainerIstGecacht(): void
    {
        self::assertInstanceOf(GecachterGeocoder::class, self::getContainer()->get(Geocoder::class));
    }

    /**
     * Die weltweite Suche für Arbeitnow (Konzept § 4.3, #231) hat eigene Einträge im Ortscache: „London“ in
     * Deutschland und „London“ weltweit vermischen sich nicht, und beide werden je einmal angefragt.
     */
    public function testWeltweiteSucheHatEigenenCacheEintrag(): void
    {
        $deutschland = MockResponse::fromFile(self::FIXTURES.'kein-treffer.json');
        $weltweit = new MockResponse('[{"lat":"51.5","lon":"-0.12"}]');
        $client = new MockHttpClient([$deutschland, $weltweit]);
        $geocoder = $this->gecacht($this->nominatim($client));

        $inDeutschland = $geocoder->geocode('London');
        $inDerWelt = $geocoder->geocode('London', weltweit: true);
        $this->em->clear();
        $nochmalDeutschland = $geocoder->geocode('london');
        $nochmalWeltweit = $geocoder->geocode(' LONDON ', weltweit: true);

        self::assertSame(2, $client->getRequestsCount());
        self::assertStringContainsString('countrycodes=de', $deutschland->getRequestUrl());
        self::assertStringNotContainsString('countrycodes', $weltweit->getRequestUrl());
        self::assertFalse($inDeutschland->istBekannt());
        self::assertFalse($nochmalDeutschland->istBekannt());
        self::assertEquals(Geocodierung::gefunden(51.5, -0.12), $inDerWelt);
        self::assertEquals($inDerWelt, $nochmalWeltweit);
        self::assertSame(['london', 'weltweit:london'], array_map(
            static fn (Ortscache $eintrag): string => $eintrag->getAnfrage(),
            $this->repository->findBy([], ['anfrage' => 'ASC']),
        ));
    }

    private function nominatim(MockHttpClient $client): NominatimGeocoder
    {
        return new NominatimGeocoder($client, new Drossel(new MockClock(), new DrosselSpeicherImArbeitsspeicher()), new NullLogger(), 'Jobfinder-Test/1.0');
    }

    private function gecacht(Geocoder $innen): GecachterGeocoder
    {
        return new GecachterGeocoder($innen, $this->repository, new MockClock());
    }
}
