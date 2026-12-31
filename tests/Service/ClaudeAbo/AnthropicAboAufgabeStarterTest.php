<?php

declare(strict_types=1);

namespace App\Tests\Service\ClaudeAbo;

use App\Service\ClaudeAbo\AboStartergebnis;
use App\Service\ClaudeAbo\AnthropicAboAufgabeStarter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Start der geplanten Aufgabe per HTTP (Konzept § 4.12, #322), ohne Netz gegen MockHttpClient.
 */
final class AnthropicAboAufgabeStarterTest extends TestCase
{
    private const string ADRESSE = 'https://api.anthropic.com/v1/claude_code/routines/trig_01ABCdef/fire';
    private const string TOKEN = 'sk-ant-oat01-geheim-1234567890';

    public function testStartetMitTokenUndOhneInhalt(): void
    {
        $antwort = new MockResponse('{"type":"routine_fire","claude_code_session_id":"session_01X","claude_code_session_url":"https://claude.ai/code/session_01X"}', ['http_code' => 200]);
        $starter = new AnthropicAboAufgabeStarter(new MockHttpClient($antwort), new MockClock('2026-12-31 10:00:00', 'Europe/Berlin'), new BufferingLogger());

        $ergebnis = $starter->starten(self::ADRESSE, self::TOKEN);

        self::assertSame(AboStartergebnis::Gestartet, $ergebnis->ergebnis);
        self::assertSame(200, $ergebnis->status);
        self::assertSame('POST', $antwort->getRequestMethod());
        self::assertSame(self::ADRESSE, $antwort->getRequestUrl());
        $header = $antwort->getRequestOptions()['headers'] ?? [];
        self::assertIsArray($header);
        self::assertContains('Authorization: Bearer '.self::TOKEN, $header);
        self::assertContains('anthropic-version: '.AnthropicAboAufgabeStarter::ANTHROPIC_VERSION, $header);
        self::assertContains('anthropic-beta: '.AnthropicAboAufgabeStarter::ANTHROPIC_BETA, $header);
        // Kein Körper: Der Start trägt keine Inhalte aus Aufträgen, auch kein Feld `text`
        self::assertSame('', $antwort->getRequestOptions()['body'] ?? '');
    }

    public function testAbgelehntBei401403Und404(): void
    {
        foreach ([401, 403, 404] as $status) {
            $logger = new BufferingLogger();
            $starter = new AnthropicAboAufgabeStarter(new MockHttpClient(new MockResponse('{"type":"error","error":{"type":"authentication_error","message":"x"}}', ['http_code' => $status])), new MockClock('2026-12-31 10:00:00', 'Europe/Berlin'), $logger);

            $ergebnis = $starter->starten(self::ADRESSE, self::TOKEN);

            self::assertSame(AboStartergebnis::Abgelehnt, $ergebnis->ergebnis);
            self::assertSame($status, $ergebnis->status);
            $log = self::alles($logger);
            self::assertStringNotContainsString(self::TOKEN, $log);
            self::assertStringNotContainsString('trig_01ABCdef', $log, 'die Adresse nennt die Aufgabe; sie steht nicht im Log');
        }
    }

    public function testGedrosseltMitRetryAfterInSekundenOderAlsDatum(): void
    {
        $uhr = new MockClock('2026-12-31 10:00:00', 'Europe/Berlin');
        $logger = new BufferingLogger();
        $sekunden = new AnthropicAboAufgabeStarter(new MockHttpClient(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '1200']])), $uhr, $logger);
        $datum = new AnthropicAboAufgabeStarter(new MockHttpClient(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => 'Thu, 31 Dec 2026 09:40:00 GMT']])), $uhr, $logger);
        $ohne = new AnthropicAboAufgabeStarter(new MockHttpClient(new MockResponse('', ['http_code' => 429])), $uhr, $logger);

        $ergebnis = $sekunden->starten(self::ADRESSE, self::TOKEN);
        self::assertSame(AboStartergebnis::Gedrosselt, $ergebnis->ergebnis);
        self::assertEquals(new \DateTimeImmutable('2026-12-31 10:20:00', new \DateTimeZone('Europe/Berlin')), $ergebnis->wiederAb);

        // 09:40 GMT ist 10:40 in Europe/Berlin (Winterzeit)
        $ergebnis = $datum->starten(self::ADRESSE, self::TOKEN);
        self::assertSame(AboStartergebnis::Gedrosselt, $ergebnis->ergebnis);
        self::assertSame((new \DateTimeImmutable('2026-12-31 09:40:00 UTC'))->getTimestamp(), $ergebnis->wiederAb?->getTimestamp());

        // Ohne lesbares Retry-After: eine Stunde
        $ergebnis = $ohne->starten(self::ADRESSE, self::TOKEN);
        self::assertSame(AboStartergebnis::Gedrosselt, $ergebnis->ergebnis);
        self::assertEquals(new \DateTimeImmutable('2026-12-31 11:00:00', new \DateTimeZone('Europe/Berlin')), $ergebnis->wiederAb);
        self::assertStringContainsString('"status":429', self::alles($logger));
    }

    public function testAndereFehlerOhneTokenImLog(): void
    {
        $logger = new BufferingLogger();
        $starter = new AnthropicAboAufgabeStarter(new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['error' => 'Verbindung zu '.self::ADRESSE.' mit '.self::TOKEN.' abgebrochen']),
            new MockResponse('{"type":"error","error":{"type":"invalid_request_error","message":"routine is paused"}}', ['http_code' => 400]),
        ]), new MockClock('2026-12-31 10:00:00', 'Europe/Berlin'), $logger);

        $serverfehler = $starter->starten(self::ADRESSE, self::TOKEN);
        $verbindung = $starter->starten(self::ADRESSE, self::TOKEN);
        $anfrage = $starter->starten(self::ADRESSE, self::TOKEN);

        self::assertSame(AboStartergebnis::Voruebergehend, $serverfehler->ergebnis);
        self::assertSame(503, $serverfehler->status);
        self::assertSame(AboStartergebnis::Voruebergehend, $verbindung->ergebnis);
        self::assertNull($verbindung->status);
        self::assertSame(AboStartergebnis::Fehler, $anfrage->ergebnis);
        self::assertSame(400, $anfrage->status);
        $log = self::alles($logger);
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString('trig_01ABCdef', $log);
        self::assertStringContainsString('503', $log);
    }

    private static function alles(BufferingLogger $logger): string
    {
        $text = '';
        foreach ($logger->cleanLogs() as $eintrag) {
            self::assertIsArray($eintrag);
            $text .= (\is_string($eintrag[1] ?? null) ? $eintrag[1] : '').' '.json_encode($eintrag[2] ?? null, \JSON_UNESCAPED_SLASHES)."\n";
        }

        return $text;
    }
}
