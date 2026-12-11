<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\HttpBaJobsuche;
use App\Tests\UnterbrocheneUhrAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpBaJobsucheTest extends TestCase
{
    private const BASIS = 'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/';

    public function testSucheFragtDieGewaehlteVersionMitApiKeyAn(): void
    {
        $antwort = new MockResponse('{"maxErgebnisse":0}', ['response_headers' => ['content-type' => 'application/json']]);
        $client = new HttpBaJobsuche(new MockHttpClient($antwort), new MockClock());

        $ergebnis = $client->suche(['was' => 'PHP', 'wo' => 'München', 'zeitarbeit' => 'false', 'size' => 25], 'v6');

        self::assertSame('GET', $antwort->getRequestMethod());
        self::assertSame(self::BASIS.'v6/jobs?was=PHP&wo=M%C3%BCnchen&zeitarbeit=false&size=25', $antwort->getRequestUrl());
        $header = $antwort->getRequestOptions()['headers'] ?? [];
        self::assertIsArray($header);
        self::assertContains('X-API-Key: jobboerse-jobsuche', $header);

        self::assertSame('v6/jobs?was=PHP&wo=M%C3%BCnchen&zeitarbeit=false&size=25', $ergebnis->pfad);
        self::assertSame(200, $ergebnis->status);
        self::assertSame('application/json', $ergebnis->contentType);
        self::assertSame('{"maxErgebnisse":0}', $ergebnis->inhalt);
        self::assertTrue($ergebnis->istJson());
    }

    public function testDetailsFragtV4MitBase64KodierterReferenznummerAn(): void
    {
        $antwort = new MockResponse('{}', ['response_headers' => ['content-type' => 'application/json']]);
        $client = new HttpBaJobsuche(new MockHttpClient($antwort), new MockClock());

        $ergebnis = $client->details('10001-1004048536-S');

        self::assertSame(self::BASIS.'v4/jobdetails/MTAwMDEtMTAwNDA0ODUzNi1T', $antwort->getRequestUrl());
        self::assertSame('v4/jobdetails/MTAwMDEtMTAwNDA0ODUzNi1T', $ergebnis->pfad);
    }

    public function testFehlerstatusWirdZurueckgegebenStattGeworfen(): void
    {
        $client = new HttpBaJobsuche(new MockHttpClient([
            new MockResponse(' ', ['http_code' => 403, 'response_headers' => ['content-type' => 'text/plain']]),
            new MockResponse('', ['http_code' => 404]),
        ]), new MockClock());

        $verboten = $client->suche(['was' => 'PHP'], 'v4');
        $unbekannt = $client->details('10000-0000000000-S');

        self::assertSame(403, $verboten->status);
        self::assertSame(' ', $verboten->inhalt);
        self::assertFalse($verboten->istJson());
        self::assertSame(404, $unbekannt->status);
        self::assertSame('', $unbekannt->inhalt);
        self::assertNull($unbekannt->contentType);
    }

    public function testHaeltEineSekundeAbstandZwischenAnfragen(): void
    {
        $uhr = new MockClock('2026-11-24 12:00:00');
        $client = new HttpBaJobsuche(new MockHttpClient([new MockResponse('{}'), new MockResponse('{}')]), $uhr);

        $client->suche(['was' => 'PHP'], 'v6');
        $client->details('10001-1004048536-S');

        self::assertSame('2026-11-24 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testAbstandZwischenAnfragenIstEinstellbar(): void
    {
        $uhr = new MockClock('2026-11-24 12:00:00');
        $client = new HttpBaJobsuche(new MockHttpClient([new MockResponse('{}'), new MockResponse('{}'), new MockResponse('{}')]), $uhr, 2.5);

        $client->suche(['was' => 'PHP'], 'v6');
        $client->suche(['was' => 'PHP', 'page' => 2], 'v6');
        $client->details('10001-1004048536-S');

        self::assertSame('2026-11-24 12:00:05', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testOhneAbstandWirdNichtGewartet(): void
    {
        $uhr = new MockClock('2026-11-24 12:00:00');
        $client = new HttpBaJobsuche(new MockHttpClient([new MockResponse('{}'), new MockResponse('{}')]), $uhr, 0.0);

        $client->suche(['was' => 'PHP'], 'v6');
        $client->suche(['was' => 'PHP', 'page' => 2], 'v6');

        self::assertSame('2026-11-24 12:00:00', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testUnterbrochenesWartenHaeltDenAbstandTrotzdemEin(): void
    {
        // Ein Signal (z. B. SIGTERM beim Stoppen des Workers) beendet sleep() vorzeitig,
        // hier nach höchstens 0,3 s. Der Abstand von 1 s bleibt trotzdem gewahrt (#131).
        $uhr = new UnterbrocheneUhrAttrappe('2026-11-24 12:00:00', 0.3);
        $client = new HttpBaJobsuche(new MockHttpClient([new MockResponse('{}'), new MockResponse('{}'), new MockResponse('{}')]), $uhr);

        $client->suche(['was' => 'PHP'], 'v6');
        $client->suche(['was' => 'PHP', 'page' => 2], 'v6');
        $client->details('10001-1004048536-S');

        self::assertSame('12:00:02.000000', $uhr->now()->format('H:i:s.u'));
        self::assertCount(8, $uhr->schlafzeiten);
    }

    public function testNegativerAbstandWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new HttpBaJobsuche(new MockHttpClient(), new MockClock(), -1.0);
    }
}
