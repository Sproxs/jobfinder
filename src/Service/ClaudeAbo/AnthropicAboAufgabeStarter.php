<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Startet die geplante Aufgabe per `POST …/v1/claude_code/routines/{id}/fire` (Anthropic, experimentelle
 * Schnittstelle, am 31.12.2026 geprüft; Konzept § 4.12, #322). Ohne Körper: Der Start trägt keine Inhalte aus
 * Aufträgen, die Aufgabe holt sie selbst über die Abo-Schnittstelle ab.
 *
 * Das Token kommt in kein Log: Es steht nur im Header, den der HTTP-Client nicht protokolliert, und eine Fehlermeldung
 * des HTTP-Clients wird nicht geloggt, nur ihre Art; als Netz maskiert der ApiKeyMaskierenProcessor jedes `sk-ant-…`.
 * Die eigenen Einträge nennen auch die Adresse nicht (sie nennt die Aufgabe); der HTTP-Client selbst protokolliert sie
 * wie jede Anfrage auf Stufe info.
 */
#[AsAlias(AboAufgabeStarter::class)]
final readonly class AnthropicAboAufgabeStarter implements AboAufgabeStarter
{
    /** Jede Version ab 2023-06-01 wird angenommen und verhält sich gleich */
    public const string ANTHROPIC_VERSION = '2026-10-21';

    /** Laut Anthropic optional; die Dokumentation der geplanten Aufgaben nennt die Schnittstelle unter diesem Header */
    public const string ANTHROPIC_BETA = 'experimental-cc-routine-2026-04-01';

    private const float TIMEOUT_SEKUNDEN = 10.0;

    /** Ohne lesbares Retry-After nach 429 */
    private const int PAUSE_OHNE_RETRY_AFTER_SEKUNDEN = 3600;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function starten(string $adresse, #[\SensitiveParameter] string $token): AboStartantwort
    {
        try {
            $antwort = $this->httpClient->request('POST', $adresse, [
                'headers' => [
                    'Authorization' => 'Bearer '.$token,
                    'anthropic-version' => self::ANTHROPIC_VERSION,
                    'anthropic-beta' => self::ANTHROPIC_BETA,
                ],
                'timeout' => self::TIMEOUT_SEKUNDEN,
                'max_duration' => self::TIMEOUT_SEKUNDEN,
            ]);
            $status = $antwort->getStatusCode();
            $kopf = $antwort->getHeaders(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Start der geplanten Aufgabe im Claude-Abo ohne Antwort ({art}).', ['art' => (new \ReflectionClass($e))->getShortName()]);

            return new AboStartantwort(AboStartergebnis::Voruebergehend);
        }

        $ergebnis = match (true) {
            $status >= 200 && $status < 300 => AboStartergebnis::Gestartet,
            \in_array($status, [401, 403, 404], true) => AboStartergebnis::Abgelehnt,
            429 === $status => AboStartergebnis::Gedrosselt,
            $status >= 500 => AboStartergebnis::Voruebergehend,
            default => AboStartergebnis::Fehler,
        };
        if (AboStartergebnis::Gestartet !== $ergebnis) {
            $this->logger->warning('Start der geplanten Aufgabe im Claude-Abo abgelehnt: HTTP {status}.', ['status' => $status]);
        }

        return new AboStartantwort(
            $ergebnis,
            $status,
            AboStartergebnis::Gedrosselt === $ergebnis ? $this->wiederAb($kopf['retry-after'][0] ?? null) : null,
        );
    }

    /**
     * Retry-After als Sekunden oder als HTTP-Datum; ohne lesbaren Wert eine Stunde.
     */
    private function wiederAb(?string $retryAfter): \DateTimeImmutable
    {
        $jetzt = $this->uhr->now();
        $wert = trim((string) $retryAfter);
        if (1 === preg_match('/^\d{1,7}$/', $wert)) {
            return $jetzt->modify(\sprintf('+%d seconds', (int) $wert));
        }
        $datum = '' === $wert ? false : \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $wert, new \DateTimeZone('UTC'));
        if (false !== $datum) {
            return $datum->setTimezone($jetzt->getTimezone());
        }

        return $jetzt->modify(\sprintf('+%d seconds', self::PAUSE_OHNE_RETRY_AFTER_SEKUNDEN));
    }
}
