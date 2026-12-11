<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\Drossel;
use App\Service\Geocoding\Geocodierung;
use App\Service\Geocoding\NominatimGeocoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class NominatimGeocoderTest extends TestCase
{
    private const USER_AGENT = 'Jobfinder-Test/1.0 (+https://example.org/jobfinder)';
    private const FIXTURES = __DIR__.'/../../Fixtures/nominatim/';

    public function testFragtSucheMitDeutschlandFilterUndIdentifizierendemUserAgent(): void
    {
        $antwort = MockResponse::fromFile(self::FIXTURES.'penzberg.json');
        $geocoder = $this->geocoder(new MockHttpClient($antwort));

        $geocoder->geocode('Penzberg');

        self::assertSame('GET', $antwort->getRequestMethod());
        $url = parse_url($antwort->getRequestUrl());
        self::assertIsArray($url);
        self::assertSame('https', $url['scheme'] ?? null);
        self::assertSame('nominatim.openstreetmap.org', $url['host'] ?? null);
        self::assertSame('/search', $url['path'] ?? null);
        parse_str($url['query'] ?? '', $parameter);
        self::assertSame('Penzberg', $parameter['q'] ?? null);
        self::assertSame('jsonv2', $parameter['format'] ?? null);
        self::assertSame('de', $parameter['countrycodes'] ?? null);
        self::assertSame('1', $parameter['limit'] ?? null);

        $header = $antwort->getRequestOptions()['headers'] ?? [];
        self::assertIsArray($header);
        self::assertContains('User-Agent: '.self::USER_AGENT, $header);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function treffer(): iterable
    {
        yield 'Ortsname' => ['Penzberg', 'penzberg.json'];
        yield 'PLZ' => ['82377', 'plz-82377.json'];
    }

    #[DataProvider('treffer')]
    public function testTrefferLiefertKoordinatenDesErstenErgebnisses(string $anfrage, string $fixture): void
    {
        $erwartet = $this->ersterTreffer($fixture);
        $geocoder = $this->geocoder(new MockHttpClient(MockResponse::fromFile(self::FIXTURES.$fixture)));

        $ergebnis = $geocoder->geocode($anfrage);

        self::assertTrue($ergebnis->istBekannt());
        self::assertSame($erwartet['lat'], $ergebnis->lat);
        self::assertSame($erwartet['lon'], $ergebnis->lon);
    }

    public function testKeinTrefferIstUnbekannt(): void
    {
        $geocoder = $this->geocoder(new MockHttpClient(MockResponse::fromFile(self::FIXTURES.'kein-treffer.json')));

        $ergebnis = $geocoder->geocode('Xyzzyqwertz Nirgendwo');

        self::assertEquals(Geocodierung::keinTreffer(), $ergebnis);
        self::assertFalse($ergebnis->istBekannt());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function fehlerhafteAntworten(): iterable
    {
        yield 'Serverfehler' => [new MockResponse('', ['http_code' => 500])];
        yield 'zu viele Anfragen' => [new MockResponse('', ['http_code' => 429])];
        yield 'gesperrt' => [new MockResponse('', ['http_code' => 403])];
        yield 'kaputtes JSON' => [new MockResponse('{nicht json', ['http_code' => 200])];
        yield 'unerwartete Struktur' => [new MockResponse('{"error":"x"}', ['http_code' => 200])];
        yield 'Koordinaten fehlen' => [new MockResponse('[{"name":"Penzberg"}]', ['http_code' => 200])];
        yield 'Netzwerkfehler' => [new MockResponse([new TransportException('Zeitüberschreitung')])];
    }

    #[DataProvider('fehlerhafteAntworten')]
    public function testFehlerIstUnbekanntOhneException(MockResponse $antwort): void
    {
        $geocoder = $this->geocoder(new MockHttpClient($antwort));

        $ergebnis = $geocoder->geocode('Penzberg');

        self::assertEquals(Geocodierung::fehler(), $ergebnis);
        self::assertFalse($ergebnis->istBekannt());
    }

    public function testDrosseltAufEineAnfrageProSekunde(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $antworten = [
            MockResponse::fromFile(self::FIXTURES.'penzberg.json'),
            MockResponse::fromFile(self::FIXTURES.'plz-82377.json'),
        ];
        $geocoder = new NominatimGeocoder(
            new MockHttpClient($antworten),
            new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher()),
            new NullLogger(),
            self::USER_AGENT,
        );

        $geocoder->geocode('Penzberg');
        $geocoder->geocode('82377');

        self::assertSame('2026-11-23 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testZweiGeocoderMitGemeinsamemSpeicherFragenHoechstensEinmalProSekundeAn(): void
    {
        // Zwei Prozesse (app-Anfrage und worker): je ein eigener Geocoder mit eigener Drossel,
        // gemeinsam ist nur der Drosselspeicher (in Produktion die Datenbank).
        $uhr = new MockClock('2026-11-23 12:00:00');
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $anfragezeiten = [];
        $client = new MockHttpClient(static function () use ($uhr, &$anfragezeiten): MockResponse {
            $anfragezeiten[] = (float) $uhr->now()->format('U.u');

            return MockResponse::fromFile(self::FIXTURES.'penzberg.json');
        });
        $app = new NominatimGeocoder($client, new Drossel($uhr, $speicher), new NullLogger(), self::USER_AGENT);
        $worker = new NominatimGeocoder($client, new Drossel($uhr, $speicher), new NullLogger(), self::USER_AGENT);

        $app->geocode('Penzberg');
        $worker->geocode('82377');
        $uhr->sleep(0.4);
        $app->geocode('Weilheim');
        $worker->geocode('München');

        self::assertCount(4, $anfragezeiten);
        for ($i = 1; $i < 4; ++$i) {
            self::assertGreaterThanOrEqual(1.0, round($anfragezeiten[$i] - $anfragezeiten[$i - 1], 6));
        }
        self::assertSame('2026-11-23 12:00:03', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testOhneFreigabeInnerhalbDerHoechstwartezeitUnbekanntOhneAnfrage(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $jetzt = (float) $uhr->now()->format('U.u');
        $speicher->reserviere($jetzt, Drossel::HOECHSTWARTEZEIT_SEKUNDEN + 1.0, $jetzt);
        $client = new MockHttpClient(MockResponse::fromFile(self::FIXTURES.'penzberg.json'));
        $geocoder = new NominatimGeocoder($client, new Drossel($uhr, $speicher), new NullLogger(), self::USER_AGENT);

        $ergebnis = $geocoder->geocode('Penzberg');

        self::assertEquals(Geocodierung::fehler(), $ergebnis);
        self::assertSame(0, $client->getRequestsCount());
        self::assertSame('2026-11-23 12:00:00', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testLeererUserAgentIstNichtErlaubt(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NominatimGeocoder(new MockHttpClient(), new Drossel(new MockClock(), new DrosselSpeicherImArbeitsspeicher()), new NullLogger(), '  ');
    }

    private function geocoder(MockHttpClient $client): NominatimGeocoder
    {
        return new NominatimGeocoder($client, new Drossel(new MockClock(), new DrosselSpeicherImArbeitsspeicher()), new NullLogger(), self::USER_AGENT);
    }

    /**
     * @return array{lat: float, lon: float}
     */
    private function ersterTreffer(string $fixture): array
    {
        $inhalt = file_get_contents(self::FIXTURES.$fixture);
        self::assertIsString($inhalt);
        $daten = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        self::assertIsArray($daten[0] ?? null);
        self::assertIsNumeric($daten[0]['lat'] ?? null);
        self::assertIsNumeric($daten[0]['lon'] ?? null);

        return ['lat' => (float) $daten[0]['lat'], 'lon' => (float) $daten[0]['lon']];
    }
}
