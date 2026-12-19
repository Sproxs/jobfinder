<?php

declare(strict_types=1);

namespace App\Tests\Service\Adzuna;

use App\Service\Adzuna\AdzunaAbfrage;
use App\Service\Adzuna\AdzunaZugangFehlt;
use App\Service\Adzuna\HttpAdzunaSuche;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpAdzunaSucheTest extends TestCase
{
    public function testFragtDieErsteSeiteFuerDeutschlandMitZugangUndParameternAb(): void
    {
        $antwort = new MockResponse('{"count":0,"results":[]}', ['response_headers' => ['content-type' => 'application/json']]);
        $suche = new HttpAdzunaSuche(new MockHttpClient($antwort), new MockClock(), 'die-app-id', 'der-app-key');

        $ergebnis = $suche->suche(new AdzunaAbfrage('PHP', 'München', 25));

        self::assertSame('GET', $antwort->getRequestMethod());
        self::assertSame(
            'https://api.adzuna.com/v1/api/jobs/de/search/1?app_id=die-app-id&app_key=der-app-key&what=PHP&where=M%C3%BCnchen&distance=25&max_days_old=30&results_per_page=50&content-type=application%2Fjson',
            $antwort->getRequestUrl(),
        );
        self::assertSame(200, $ergebnis->status);
        self::assertSame('{"count":0,"results":[]}', $ergebnis->inhalt);
    }

    public function testFehlerstatusWirdZurueckgegebenStattGeworfen(): void
    {
        $suche = new HttpAdzunaSuche(new MockHttpClient(new MockResponse('{"exception":"AUTH_FAIL"}', ['http_code' => 401])), new MockClock(), 'id', 'key');

        self::assertSame(401, $suche->suche(new AdzunaAbfrage('PHP', null, null))->status);
    }

    public function testOhneZugangWirdNichtAbgefragt(): void
    {
        $client = new MockHttpClient(static fn (): never => throw new \LogicException('Keine Anfrage erwartet.'));
        $suche = new HttpAdzunaSuche($client, new MockClock(), '', ' ');

        self::assertFalse($suche->istEingerichtet());
        $this->expectException(AdzunaZugangFehlt::class);
        $suche->suche(new AdzunaAbfrage('PHP', null, null));
    }

    public function testHaeltZwischenZweiAnfragenDenAbstandEin(): void
    {
        $uhr = new MockClock('2026-12-19 10:00:00');
        $suche = new HttpAdzunaSuche(new MockHttpClient([new MockResponse('{}'), new MockResponse('{}')]), $uhr, 'id', 'key', 3.0);

        $suche->suche(new AdzunaAbfrage('PHP', null, null));
        $vorher = (float) $uhr->now()->format('U.u');
        $suche->suche(new AdzunaAbfrage('Go', null, null));

        self::assertEqualsWithDelta(3.0, (float) $uhr->now()->format('U.u') - $vorher, 0.001);
    }
}
