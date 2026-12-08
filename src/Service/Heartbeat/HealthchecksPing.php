<?php

declare(strict_types=1);

namespace App\Service\Heartbeat;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pingt die Check-URL bei healthchecks.io per GET (HEARTBEAT_PING_URL).
 *
 * Ein fehlgeschlagener Ping wird nicht wiederholt, nur gewarnt: Der nächste Heartbeat
 * pingt fünf Minuten später ohnehin wieder, und healthchecks.io meldet sich erst nach
 * der dort eingestellten Karenzzeit. Die URL enthält die geheime Check-ID und steht
 * deshalb nie in der Warnung: Jede URL in der Fehlermeldung wird durch Schema und Host
 * ersetzt, auch wenn der HTTP-Client sie anders schreibt als in HEARTBEAT_PING_URL (#84).
 * Für die Einträge des HTTP-Clients selbst sorgt der PingUrlMaskierenProcessor.
 */
#[AsAlias(HeartbeatPing::class)]
final readonly class HealthchecksPing implements HeartbeatPing
{
    private const float TIMEOUT_SEKUNDEN = 5.0;

    private string $url;

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        #[Autowire(env: 'HEARTBEAT_PING_URL')]
        string $url,
    ) {
        $this->url = trim($url);
    }

    public function istEingerichtet(): bool
    {
        return '' !== $this->url;
    }

    public function pingen(): void
    {
        if (!$this->istEingerichtet()) {
            return;
        }

        try {
            $status = $this->httpClient->request('GET', $this->url, [
                'timeout' => self::TIMEOUT_SEKUNDEN,
                'max_duration' => self::TIMEOUT_SEKUNDEN,
            ])->getStatusCode();
        } catch (ExceptionInterface $e) {
            $this->warnen($e->getMessage());

            return;
        }

        if ($status < 200 || $status >= 300) {
            $this->warnen(\sprintf('HTTP %d', $status));
        }
    }

    private function warnen(string $fehler): void
    {
        $this->logger->warning('Ping an healthchecks.io ({ziel}) fehlgeschlagen: {fehler}', [
            'ziel' => $this->ziel(),
            'fehler' => preg_replace('~[a-z][a-z0-9+.-]*://[^\s"\']*~i', $this->ziel(), $fehler) ?? '(Fehlermeldung nicht lesbar)',
        ]);
    }

    /**
     * Schema und Host der Ping-URL, ohne die geheime Check-ID.
     */
    private function ziel(): string
    {
        $teile = parse_url($this->url);
        if (false === $teile || !isset($teile['host'])) {
            return '(ungültige URL)';
        }

        return ($teile['scheme'] ?? 'https').'://'.$teile['host'];
    }
}
