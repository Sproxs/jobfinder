<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Service\Llm\AnthropicLlmAnbieter;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Anbindung der Anthropic-API über das SDK, ohne Netz: Die Antworten kommen aus einem MockHttpClient und
 * folgen dem Format der Messages-API (keine echten Antworten, es gab noch keinen Key).
 */
final class AnthropicLlmAnbieterTest extends TestCase
{
    public const string KEY = 'sk-ant-api03-testkey-0123456789abcdefghijklmnopqrstuvwxyz';
    public const string ANDERER_KEY = 'sk-ant-api03-eigener-key-9876543210zyxwvutsrqponmlkjihgfedcba';

    public function testSchicktSystempromptEingabeSchemaUndModellUndLiestDieAntwort(): void
    {
        /** @var list<array{methode: string, url: string, optionen: array<string, mixed>}> $anfragen */
        $anfragen = [];
        $http = new MockHttpClient(
            /** @param array<string, mixed> $optionen */
            static function (string $methode, string $url, array $optionen) use (&$anfragen): MockResponse {
                $anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen];

                return self::nachricht('{"antwort":"Hallo","zahl":3}', inputTokens: 812, outputTokens: 17, modell: 'claude-haiku-5-5-20261101');
            },
        );
        $schema = ['type' => 'object', 'properties' => ['antwort' => ['type' => 'string']], 'required' => ['antwort'], 'additionalProperties' => false];

        $antwort = $this->anbieter($http)->anfragen(new LlmAnfrage('Sei knapp.', 'Sag Hallo.', $schema, LlmZweck::Probe, self::jobsuchender(), maxTokens: 256), self::KEY);

        self::assertSame(['antwort' => 'Hallo', 'zahl' => 3], $antwort->daten);
        self::assertSame('claude-haiku-5-5-20261101', $antwort->verbrauch->modell);
        self::assertSame(812, $antwort->verbrauch->inputTokens);
        self::assertSame(17, $antwort->verbrauch->outputTokens);

        self::assertCount(1, $anfragen);
        self::assertSame('POST', $anfragen[0]['methode']);
        self::assertSame('https://api.anthropic.com/v1/messages', $anfragen[0]['url']);
        $header = $anfragen[0]['optionen']['headers'] ?? [];
        self::assertIsArray($header);
        $header = implode("\n", array_map(static fn (mixed $zeile): string => \is_string($zeile) ? $zeile : '', $header));
        self::assertStringContainsString(self::KEY, $header, 'der Key geht im Header mit');
        $body = json_decode(self::body($anfragen[0]['optionen']), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('claude-haiku-5-5', $body['model']);
        self::assertSame(256, $body['max_tokens']);
        self::assertSame('Sei knapp.', $body['system']);
        self::assertSame([['role' => 'user', 'content' => 'Sag Hallo.']], $body['messages']);
        self::assertSame(['format' => ['type' => 'json_schema', 'schema' => $schema]], $body['output_config']);
    }

    public function testJederCallGehtMitDemMitgegebenenKeyRaus(): void
    {
        /** @var list<string> $header */
        $header = [];
        $http = new MockHttpClient(
            /** @param array<string, mixed> $optionen */
            static function (string $methode, string $url, array $optionen) use (&$header): MockResponse {
                $zeilen = $optionen['headers'] ?? [];
                self::assertIsArray($zeilen);
                $header[] = implode("\n", array_map(static fn (mixed $zeile): string => \is_string($zeile) ? $zeile : '', $zeilen));

                return self::nachricht('{}');
            },
        );
        $anbieter = $this->anbieter($http);

        $anbieter->anfragen($this->anfrage(), self::KEY);
        $anbieter->anfragen($this->anfrage(), self::ANDERER_KEY);

        self::assertCount(2, $header);
        self::assertStringContainsString(self::KEY, $header[0]);
        self::assertStringNotContainsString(self::ANDERER_KEY, $header[0]);
        self::assertStringContainsString(self::ANDERER_KEY, $header[1], 'kein Key aus einem früheren Call');
        self::assertStringNotContainsString(self::KEY, $header[1]);
    }

    public function testOhneKeyGehtKeineAnfrageRaus(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => self::fail('keine Anfrage erwartet'));

        $fehler = $this->fehler($this->anbieter($http), '  ');

        self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
    }

    public function testDasModellKommtAusDerEinstellung(): void
    {
        $anbieter = new AnthropicLlmAnbieter(new MockHttpClient(), 'claude-sonnet-5-5', 0);

        self::assertSame('claude-sonnet-5-5', $anbieter->modell());
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function modelleDerAnfrage(): iterable
    {
        yield 'Modell der Anfrage (Anschreiben)' => ['claude-sonnet-5-5', 'claude-sonnet-5-5'];
        yield 'Modell der Anfrage mit Leerraum' => ['  claude-sonnet-5-5 ', 'claude-sonnet-5-5'];
        yield 'ohne Modell: LLM_MODELL' => [null, 'claude-haiku-5-5'];
        yield 'leeres Modell: LLM_MODELL' => ['  ', 'claude-haiku-5-5'];
    }

    /**
     * Gibt die Antwort kein Modell an, steht im Verbrauch das Modell, mit dem der Call rausging.
     */
    #[DataProvider('modelleDerAnfrage')]
    public function testDasModellDerAnfrageGehtRausUndStehtImVerbrauch(?string $modellDerAnfrage, string $erwartet): void
    {
        /** @var list<string> $bodies */
        $bodies = [];
        $http = new MockHttpClient(
            /** @param array<string, mixed> $optionen */
            static function (string $methode, string $url, array $optionen) use (&$bodies): MockResponse {
                $bodies[] = self::body($optionen);

                return self::nachricht('{"antwort":"ok"}', modell: '');
            },
        );
        $anfrage = new LlmAnfrage('System', 'Eingabe', ['type' => 'object'], LlmZweck::Probe, self::jobsuchender(), modell: $modellDerAnfrage);

        $antwort = $this->anbieter($http)->anfragen($anfrage, self::KEY);

        self::assertCount(1, $bodies);
        $body = json_decode($bodies[0], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame($erwartet, $body['model']);
        self::assertSame($erwartet, $antwort->verbrauch->modell, 'Fallback bei leerem model in der Antwort');
    }

    /**
     * @return iterable<string, array{MockResponse, LlmFehlergrund, string}>
     */
    public static function httpFehler(): iterable
    {
        yield 'Ratenlimit' => [self::fehlerantwort(429, 'rate_limit_error', 'Number of request tokens has exceeded your per-minute rate limit'), LlmFehlergrund::Ratenlimit, 'HTTP 429 rate_limit_error'];
        yield 'Serverfehler' => [self::fehlerantwort(500, 'api_error', 'Internal server error'), LlmFehlergrund::Serverfehler, 'HTTP 500'];
        yield 'überlastet' => [self::fehlerantwort(529, 'overloaded_error', 'Overloaded'), LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error'];
        yield 'Key ungültig' => [self::fehlerantwort(401, 'authentication_error', 'invalid x-api-key'), LlmFehlergrund::Zugang, 'HTTP 401 authentication_error'];
        yield 'keine Berechtigung' => [self::fehlerantwort(403, 'permission_error', 'Your API key does not have permission'), LlmFehlergrund::Zugang, 'HTTP 403'];
        yield 'unbekanntes Modell' => [self::fehlerantwort(404, 'not_found_error', 'model: claude-gibtsnicht'), LlmFehlergrund::Anfrage, 'model: claude-gibtsnicht'];
        yield 'ungültige Anfrage' => [self::fehlerantwort(400, 'invalid_request_error', 'max_tokens: must be at least 1'), LlmFehlergrund::Anfrage, 'max_tokens'];
        yield 'Guthaben aufgebraucht (Vorauszahlung)' => [self::fehlerantwort(400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.'), LlmFehlergrund::GuthabenAufgebraucht, 'credit balance is too low'];
        yield 'Guthaben aufgebraucht (402)' => [self::fehlerantwort(402, 'billing_error', 'There is an issue with your billing'), LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 402 billing_error'];
    }

    #[DataProvider('httpFehler')]
    public function testHttpFehlerErgebenEinenLlmFehlerMitGrundUndOhneVerbrauch(MockResponse $antwort, LlmFehlergrund $grund, string $meldung): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient($antwort)));

        self::assertSame($grund, $fehler->grund);
        self::assertStringContainsString($meldung, $fehler->getMessage());
        self::assertNull($fehler->verbrauch, 'ohne Antwort des Modells gibt es keinen Verbrauch');
        self::assertStringNotContainsString(self::KEY, $fehler->getMessage());
        self::assertNull($fehler->getPrevious(), 'die Exception des SDK trägt die Anfrage samt Key');
    }

    public function testNetzfehler(): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host: api.anthropic.com']))));

        self::assertSame(LlmFehlergrund::Netz, $fehler->grund);
        self::assertStringContainsString('api.anthropic.com', $fehler->getMessage());
        self::assertNull($fehler->verbrauch);
        self::assertNull($fehler->getPrevious());
    }

    public function testDasSdkWiederholt429Und5xxVorDemFehler(): void
    {
        $antworten = [
            self::fehlerantwort(429, 'rate_limit_error', 'langsamer', ['retry-after-ms' => '1']),
            self::fehlerantwort(529, 'overloaded_error', 'Overloaded', ['retry-after-ms' => '1']),
            self::nachricht('{"antwort":"endlich"}'),
        ];
        $anzahl = 0;
        $http = new MockHttpClient(static function () use (&$antworten, &$anzahl): MockResponse {
            ++$anzahl;

            return array_shift($antworten) ?? self::fail('zu viele Anfragen');
        });

        $antwort = $this->anbieter($http, wiederholungen: 2)->anfragen($this->anfrage(), self::KEY);

        self::assertSame(['antwort' => 'endlich'], $antwort->daten);
        self::assertSame(3, $anzahl);
    }

    public function testEineAbgelehnteAntwortIstEinFehlerMitVerbrauch(): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient(self::nachricht('', stopReason: 'refusal', inputTokens: 900, outputTokens: 4))));

        self::assertSame(LlmFehlergrund::Ablehnung, $fehler->grund);
        self::assertNotNull($fehler->verbrauch);
        self::assertSame(900, $fehler->verbrauch->inputTokens);
        self::assertSame(4, $fehler->verbrauch->outputTokens);
    }

    public function testEineAbgeschnitteneAntwortIstEinFehlerMitVerbrauch(): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient(self::nachricht('{"antwort":"Hal', stopReason: 'max_tokens', inputTokens: 5000, outputTokens: 2048))));

        self::assertSame(LlmFehlergrund::Abgeschnitten, $fehler->grund);
        self::assertSame(2048, $fehler->verbrauch?->outputTokens);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltigeTexte(): iterable
    {
        yield 'kein JSON' => ['Hallo!'];
        yield 'leer' => [''];
        yield 'Liste statt Objekt' => ['["a","b"]'];
        yield 'Zahl' => ['42'];
    }

    #[DataProvider('ungueltigeTexte')]
    public function testEineAntwortOhneJsonObjektIstEinFehlerMitVerbrauch(string $text): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient(self::nachricht($text, inputTokens: 300, outputTokens: 12))));

        self::assertSame(LlmFehlergrund::UngueltigeAntwort, $fehler->grund);
        self::assertSame(300, $fehler->verbrauch?->inputTokens);
    }

    public function testEinLeeresObjektIstGueltig(): void
    {
        $antwort = $this->anbieter(new MockHttpClient(self::nachricht('{}')))->anfragen($this->anfrage(), self::KEY);

        self::assertSame([], $antwort->daten);
    }

    public function testDerKeyStehtNieInDerMeldungAuchWennDerAnbieterIhnZitiert(): void
    {
        $fehler = $this->fehler($this->anbieter(new MockHttpClient(self::fehlerantwort(401, 'authentication_error', 'invalid x-api-key '.self::KEY))));

        self::assertStringNotContainsString(self::KEY, $fehler->getMessage());
        self::assertStringContainsString('invalid x-api-key ***', $fehler->getMessage());
    }

    public function testKeyPruefenFragtDieModelllisteMitDemGeprueftenKeyAb(): void
    {
        /** @var list<array{methode: string, url: string, optionen: array<string, mixed>}> $anfragen */
        $anfragen = [];
        $http = new MockHttpClient(
            /** @param array<string, mixed> $optionen */
            static function (string $methode, string $url, array $optionen) use (&$anfragen): MockResponse {
                $anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen];

                return self::modellliste();
            },
        );
        $anbieter = new AnthropicLlmAnbieter($http, 'claude-haiku-5-5', 0);

        $anbieter->keyPruefen(self::ANDERER_KEY);

        self::assertCount(1, $anfragen);
        self::assertSame('GET', $anfragen[0]['methode']);
        self::assertStringStartsWith('https://api.anthropic.com/v1/models', $anfragen[0]['url']);
        $header = $anfragen[0]['optionen']['headers'] ?? [];
        self::assertIsArray($header);
        $header = implode("\n", array_map(static fn (mixed $zeile): string => \is_string($zeile) ? $zeile : '', $header));
        self::assertStringContainsString(self::ANDERER_KEY, $header, 'geprüft wird der eingegebene Key');
    }

    /**
     * @return iterable<string, array{MockResponse, LlmFehlergrund}>
     */
    public static function abgelehnteKeys(): iterable
    {
        yield 'Key ungültig' => [self::fehlerantwort(401, 'authentication_error', 'invalid x-api-key '.self::ANDERER_KEY), LlmFehlergrund::Zugang];
        yield 'keine Berechtigung' => [self::fehlerantwort(403, 'permission_error', 'Your API key does not have permission'), LlmFehlergrund::Zugang];
        yield 'überlastet' => [self::fehlerantwort(529, 'overloaded_error', 'Overloaded'), LlmFehlergrund::Serverfehler];
        yield 'nicht erreichbar' => [new MockResponse('', ['error' => 'Could not resolve host: api.anthropic.com']), LlmFehlergrund::Netz];
    }

    #[DataProvider('abgelehnteKeys')]
    public function testKeyPruefenMeldetAblehnungUndNichterreichbarkeitOhneDenKey(MockResponse $antwort, LlmFehlergrund $grund): void
    {
        try {
            $this->anbieter(new MockHttpClient($antwort))->keyPruefen(self::ANDERER_KEY);
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $fehler) {
            self::assertSame($grund, $fehler->grund);
            self::assertStringNotContainsString(self::ANDERER_KEY, $fehler->getMessage());
            self::assertNull($fehler->getPrevious(), 'die Exception des SDK trägt die Anfrage samt Key');
        }
    }

    private function anbieter(MockHttpClient $http, int $wiederholungen = 0): AnthropicLlmAnbieter
    {
        return new AnthropicLlmAnbieter($http, 'claude-haiku-5-5', $wiederholungen);
    }

    private function anfrage(): LlmAnfrage
    {
        return new LlmAnfrage('System', 'Eingabe', ['type' => 'object'], LlmZweck::Probe, self::jobsuchender());
    }

    private static function jobsuchender(): Jobsuchender
    {
        return new Jobsuchender('nutzer@example.org', new \DateTimeImmutable('2026-12-01'));
    }

    private function fehler(AnthropicLlmAnbieter $anbieter, string $apiKey = self::KEY): LlmFehler
    {
        try {
            $anbieter->anfragen($this->anfrage(), $apiKey);
        } catch (LlmFehler $fehler) {
            return $fehler;
        }

        self::fail('LlmFehler erwartet');
    }

    /**
     * Antwort der Messages-API mit einem Textblock.
     */
    public static function nachricht(string $text, string $stopReason = 'end_turn', int $inputTokens = 100, int $outputTokens = 20, string $modell = 'claude-haiku-5-5'): MockResponse
    {
        $inhalt = '' === $text ? [] : [['type' => 'text', 'text' => $text]];

        return new MockResponse(json_encode([
            'id' => 'msg_01Test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $modell,
            'content' => $inhalt,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        ], \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * Antwort der Models-API (`GET /v1/models`) mit einem Modell, im dokumentierten Format.
     */
    public static function modellliste(): MockResponse
    {
        return new MockResponse(json_encode([
            'data' => [[
                'type' => 'model',
                'id' => 'claude-haiku-5-5',
                'display_name' => 'Claude Haiku 5.5',
                'created_at' => '2026-11-01T00:00:00Z',
            ]],
            'has_more' => true,
            'first_id' => 'claude-haiku-5-5',
            'last_id' => 'claude-haiku-5-5',
        ], \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * Fehlerantwort der API im dokumentierten Format.
     *
     * @param array<string, string> $header
     */
    public static function fehlerantwort(int $status, string $typ, string $meldung, array $header = []): MockResponse
    {
        return new MockResponse(json_encode([
            'type' => 'error',
            'error' => ['type' => $typ, 'message' => $meldung],
            'request_id' => 'req_01Test',
        ], \JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json', 'x-should-retry' => 'true', ...$header]]);
    }

    /**
     * @param array<mixed> $optionen
     */
    private static function body(array $optionen): string
    {
        $body = $optionen['body'] ?? '';
        if (\is_string($body)) {
            return $body;
        }
        if (\is_callable($body)) {
            $text = '';
            while (\is_string($teil = $body(16384)) && '' !== $teil) {
                $text .= $teil;
            }

            return $text;
        }

        return '';
    }
}
