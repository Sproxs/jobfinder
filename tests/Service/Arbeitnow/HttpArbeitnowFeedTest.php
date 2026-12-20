<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Service\Arbeitnow\ArbeitnowFeedFehler;
use App\Service\Arbeitnow\HttpArbeitnowFeed;
use App\Tests\Fixtures\ArbeitnowFixturesTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Abruf einer Seite des Arbeitnow-Feeds (docs/quellen.md, „Arbeitnow“): gegen die gespeicherten echten Antworten in
 * tests/Fixtures/arbeitnow/ und gegen im Test gebaute Antworten im Aufbau des Feeds (`data`, `links`, `meta`).
 */
final class HttpArbeitnowFeedTest extends TestCase
{
    private const string USER_AGENT = 'Jobfinder-Test/1.0 (+https://example.org/jobfinder)';

    public function testFragtDieSeiteMitDemUserAgentAusDerKonfigurationAb(): void
    {
        $antwort = new MockResponse(self::antwort([['slug' => 'a'], ['slug' => 'b']]));
        $feed = new HttpArbeitnowFeed(new MockHttpClient($antwort), self::USER_AGENT);

        $seite = $feed->seite(3);

        self::assertSame([['slug' => 'a'], ['slug' => 'b']], $seite);
        self::assertSame('GET', $antwort->getRequestMethod());
        self::assertSame('https://www.arbeitnow.com/api/job-board-api?page=3', $antwort->getRequestUrl());
        $header = $antwort->getRequestOptions()['headers'] ?? [];
        self::assertIsArray($header);
        self::assertContains('User-Agent: '.self::USER_AGENT, $header);
    }

    public function testLiestDieGespeicherteSeite(): void
    {
        $antwort = MockResponse::fromFile(ArbeitnowFixturesTest::VERZEICHNIS.'/seite-1.json');
        $feed = new HttpArbeitnowFeed(new MockHttpClient($antwort), self::USER_AGENT);

        $seite = $feed->seite(1);

        self::assertCount(13, $seite);
        $erste = $seite[0];
        self::assertIsArray($erste);
        self::assertSame('senior-account-executive-enterprise-sales-berlin-munich-195193', $erste['slug'] ?? null);
        self::assertSame('Berlin; Munich', $erste['location'] ?? null);
        self::assertSame(1797652518, $erste['created_at'] ?? null);
    }

    /**
     * Einträge, die keine Objekte sind, gibt der Feed weiter, damit der Lauf sie als übersprungen zählt.
     */
    public function testGibtEintraegeOhneObjektWeiter(): void
    {
        $antwort = new MockResponse('{"data":["kein Objekt",{"slug":"a"},null]}');
        $feed = new HttpArbeitnowFeed(new MockHttpClient($antwort), self::USER_AGENT);

        self::assertSame(['kein Objekt', ['slug' => 'a'], null], $feed->seite(1));
    }

    public function testLiestDieGespeicherteLeereSeite(): void
    {
        $antwort = MockResponse::fromFile(ArbeitnowFixturesTest::VERZEICHNIS.'/leer.json');
        $feed = new HttpArbeitnowFeed(new MockHttpClient($antwort), self::USER_AGENT);

        self::assertSame([], $feed->seite(100));
    }

    public function testNachDerLetztenSeiteKommtEineLeereListe(): void
    {
        $feed = new HttpArbeitnowFeed(new MockHttpClient(new MockResponse(self::antwort([]))), self::USER_AGENT);

        self::assertSame([], $feed->seite(40));
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function fehler(): iterable
    {
        yield 'HTTP 503' => [new MockResponse('', ['http_code' => 503]), 'Seite 1: HTTP 503'];
        yield 'kein JSON' => [new MockResponse('<html>'), 'Seite 1: kein gültiges JSON'];
        yield 'ohne data' => [new MockResponse('{"message":"Too Many Attempts."}'), 'Seite 1: Antwort ohne Liste „data“'];
        yield 'Netzfehler' => [new MockResponse('', ['error' => 'Verbindung abgebrochen']), 'Seite 1: Verbindung abgebrochen'];
    }

    #[DataProvider('fehler')]
    public function testFehlerWerdenZuArbeitnowFeedFehler(MockResponse $antwort, string $meldung): void
    {
        $feed = new HttpArbeitnowFeed(new MockHttpClient($antwort), self::USER_AGENT);

        $this->expectException(ArbeitnowFeedFehler::class);
        $this->expectExceptionMessage($meldung);

        $feed->seite(1);
    }

    public function testOhneUserAgentStartetDerFeedNicht(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new HttpArbeitnowFeed(new MockHttpClient(), ' ');
    }

    /**
     * @param list<array<string, mixed>> $daten
     */
    private static function antwort(array $daten): string
    {
        return json_encode([
            'data' => $daten,
            'links' => ['first' => null, 'last' => null, 'prev' => null, 'next' => null],
            'meta' => ['current_page' => 1, 'per_page' => 100],
        ], \JSON_THROW_ON_ERROR);
    }
}
