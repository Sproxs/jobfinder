<?php

declare(strict_types=1);

namespace App\Service\Llm;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\Message;
use Anthropic\Messages\TextBlock;
use Anthropic\RequestOptions;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * LLM-Calls über die Anthropic-API mit dem offiziellen PHP-SDK `anthropic-ai/sdk` (ADR 0005).
 *
 * Die Antwort kommt als strukturierte Ausgabe (`output_config.format` mit JSON-Schema). Das SDK wiederholt
 * Netzfehler, 429 und 5xx selbst ({@see self::WIEDERHOLUNGEN}-mal mit Wartezeit); erst danach wird daraus
 * ein LlmFehler. HTTP läuft über den HTTP-Client von Symfony (PSR-18), damit Timeouts greifen und Tests ohne
 * Netz auskommen.
 *
 * Jeder Call geht mit dem Key des Jobsuchenden raus, den Llm unmittelbar davor entschlüsselt (ADR 0006); einen Key
 * des Servers gibt es nicht. Vor dem Speichern eines eigenen API-Keys prüft keyPruefen() ihn mit der kostenlosen
 * Modellliste (K4).
 *
 * Der API-Key steht nur im Header der Anfrage und wird nach dem Call nicht aufbewahrt. Fehlermeldungen entstehen hier aus HTTP-Status, Fehlertyp und
 * Meldung des Anbieters; Exceptions des SDK (die die Anfrage samt Header tragen) werden nicht weitergereicht.
 */
#[AsAlias(LlmAnbieter::class)]
final class AnthropicLlmAnbieter implements LlmAnbieter
{
    public const string API_URL = 'https://api.anthropic.com';

    /** Wiederholungen des SDK bei Netzfehlern, 429 und 5xx */
    public const int WIEDERHOLUNGEN = 2;

    /** Höchstdauer einer einzelnen HTTP-Anfrage in Sekunden */
    private const float TIMEOUT_SEKUNDEN = 120.0;

    /** Höchstdauer der Key-Prüfung beim Speichern; der Jobsuchende wartet darauf */
    private const float PRUEF_TIMEOUT_SEKUNDEN = 15.0;

    private readonly string $modell;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire(env: 'LLM_MODELL')]
        string $modell,
        private readonly int $wiederholungen = self::WIEDERHOLUNGEN,
    ) {
        $this->modell = trim($modell);
    }

    public function modell(): string
    {
        return $this->modell;
    }

    public function anfragen(LlmAnfrage $anfrage, #[\SensitiveParameter] string $apiKey): LlmAntwort
    {
        $apiKey = trim($apiKey);
        if ('' === $apiKey) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, 'leerer API-Key');
        }

        $modell = null === $anfrage->modell || '' === trim($anfrage->modell) ? $this->modell : trim($anfrage->modell);

        try {
            $nachricht = $this->neuerClient($apiKey, self::TIMEOUT_SEKUNDEN)->messages->create(
                maxTokens: $anfrage->maxTokens,
                messages: [['role' => 'user', 'content' => $anfrage->eingabe]],
                model: $modell,
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $anfrage->schema]],
                system: $anfrage->systemprompt,
            );
        } catch (APIConnectionException $e) {
            throw new LlmFehler(LlmFehlergrund::Netz, $this->ohneKey($e->getMessage(), $apiKey));
        } catch (APIStatusException $e) {
            throw $this->httpFehler($e, $apiKey);
        } catch (APIException $e) {
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, $this->ohneKey($e->getMessage(), $apiKey));
        } catch (AnthropicException|\UnexpectedValueException|\TypeError $e) {
            // z. B. eine Antwort, die das SDK nicht als Nachricht lesen kann
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, $e::class);
        }

        return $this->antwort($nachricht, $modell);
    }

    /**
     * Ruft die kostenlose Modellliste (`GET /v1/models`) mit dem zu prüfenden Key ab (K4). Nur der HTTP-Status
     * zählt; den Inhalt der Liste braucht es nicht.
     */
    public function keyPruefen(#[\SensitiveParameter] string $apiKey): void
    {
        $apiKey = trim($apiKey);
        if ('' === $apiKey) {
            throw new LlmFehler(LlmFehlergrund::Zugang, 'leerer API-Key');
        }

        try {
            $this->neuerClient($apiKey, self::PRUEF_TIMEOUT_SEKUNDEN)->models->raw->list(['limit' => 1]);
        } catch (APIConnectionException $e) {
            throw new LlmFehler(LlmFehlergrund::Netz, $this->ohneKey($e->getMessage(), $apiKey));
        } catch (APIStatusException $e) {
            throw $this->httpFehler($e, $apiKey);
        } catch (APIException $e) {
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, $this->ohneKey($e->getMessage(), $apiKey));
        } catch (AnthropicException|\UnexpectedValueException|\TypeError $e) {
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, $e::class);
        }
    }

    private function antwort(Message $nachricht, string $modell): LlmAntwort
    {
        $verbrauch = new Tokenverbrauch(
            '' === $nachricht->model ? $modell : $nachricht->model,
            $nachricht->usage->inputTokens,
            $nachricht->usage->outputTokens,
        );

        $stopReason = $nachricht->stopReason;
        if ('refusal' === $stopReason) {
            throw new LlmFehler(LlmFehlergrund::Ablehnung, 'stop_reason refusal', $verbrauch);
        }
        if ('max_tokens' === $stopReason || 'model_context_window_exceeded' === $stopReason) {
            throw new LlmFehler(LlmFehlergrund::Abgeschnitten, 'stop_reason '.$stopReason, $verbrauch);
        }

        $text = '';
        foreach ($nachricht->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }

        try {
            $daten = json_decode($text, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, '' === trim($text) ? 'kein Text in der Antwort' : 'kein JSON ('.$e->getMessage().')', $verbrauch);
        }
        if (!\is_array($daten) || ([] !== $daten && array_is_list($daten))) {
            throw new LlmFehler(LlmFehlergrund::UngueltigeAntwort, 'JSON ist kein Objekt', $verbrauch);
        }

        $objekt = [];
        foreach ($daten as $schluessel => $wert) {
            $objekt[(string) $schluessel] = $wert;
        }

        return new LlmAntwort($objekt, $verbrauch);
    }

    private function httpFehler(APIStatusException $e, #[\SensitiveParameter] string $apiKey): LlmFehler
    {
        $status = $e->status ?? 0;
        $typ = $e->getType();
        $meldung = $e->getAPIMessage();
        $grund = match (true) {
            429 === $status => LlmFehlergrund::Ratenlimit,
            $status >= 500 => LlmFehlergrund::Serverfehler,
            401 === $status, 403 === $status => LlmFehlergrund::Zugang,
            self::istGuthabenAufgebraucht($status, $typ, $meldung) => LlmFehlergrund::GuthabenAufgebraucht,
            default => LlmFehlergrund::Anfrage,
        };

        $einzelheiten = 'HTTP '.$status;
        if (null !== $typ) {
            $einzelheiten .= ' '.$typ;
        }
        if (null !== $meldung && '' !== trim($meldung)) {
            $einzelheiten .= ' – '.$meldung;
        }

        return new LlmFehler($grund, $this->ohneKey($einzelheiten, $apiKey));
    }

    /**
     * Aufgebrauchtes Guthaben meldet Anthropic als HTTP 402 bzw. Fehlertyp `billing_error`, bei Konten mit Vorauszahlung
     * als HTTP 400 mit „Your credit balance is too low …“.
     */
    private static function istGuthabenAufgebraucht(int $status, ?string $typ, ?string $meldung): bool
    {
        return 402 === $status
            || 'billing_error' === $typ
            || (400 === $status && null !== $meldung && str_contains(strtolower($meldung), 'credit balance'));
    }

    /**
     * Sicherheitsnetz: Sollte der Anbieter den Key je in einer Meldung wiederholen, fliegt er hier raus.
     */
    private function ohneKey(string $text, #[\SensitiveParameter] string $apiKey): string
    {
        return '' === $apiKey ? $text : str_replace($apiKey, '***', $text);
    }

    private function neuerClient(#[\SensitiveParameter] string $apiKey, float $timeout): Client
    {
        $psr18 = new Psr18Client($this->httpClient->withOptions([
            'timeout' => $timeout,
            'max_duration' => $timeout,
        ]));

        return new Client(
            apiKey: $apiKey,
            baseUrl: self::API_URL,
            requestOptions: RequestOptions::with(
                maxRetries: $this->wiederholungen,
                transporter: $psr18,
                uriFactory: $psr18,
                streamFactory: $psr18,
                requestFactory: $psr18,
            ),
            openTelemetry: false,
        );
    }
}
