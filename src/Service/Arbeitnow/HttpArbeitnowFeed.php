<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ruft Seiten des Arbeitnow-Feeds ab (docs/quellen.md, „Arbeitnow“). Kein Key; der User-Agent ist derselbe wie bei
 * Nominatim (NOMINATIM_USER_AGENT), damit Arbeitnow den Absender erkennt („please do not abuse“).
 */
#[AsAlias(ArbeitnowFeed::class)]
final readonly class HttpArbeitnowFeed implements ArbeitnowFeed
{
    public const string URL = 'https://www.arbeitnow.com/api/job-board-api';

    /** Eine Seite ist rund 2 MB groß */
    private const float TIMEOUT_SEKUNDEN = 30.0;

    private string $userAgent;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'NOMINATIM_USER_AGENT')]
        string $userAgent,
    ) {
        $userAgent = trim($userAgent);
        if ('' === $userAgent) {
            throw new \InvalidArgumentException('NOMINATIM_USER_AGENT darf nicht leer sein (User-Agent für Arbeitnow).');
        }
        $this->userAgent = $userAgent;
    }

    public function seite(int $nummer): array
    {
        try {
            $antwort = $this->httpClient->request('GET', self::URL, [
                'query' => ['page' => $nummer],
                'headers' => [
                    'User-Agent' => $this->userAgent,
                    'Accept' => 'application/json',
                ],
                'timeout' => self::TIMEOUT_SEKUNDEN,
                'max_duration' => self::TIMEOUT_SEKUNDEN,
            ]);
            $inhalt = $antwort->getContent();
        } catch (ExceptionInterface $e) {
            throw new ArbeitnowFeedFehler(\sprintf('Seite %d: %s', $nummer, $e->getMessage()), previous: $e);
        }

        try {
            $json = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ArbeitnowFeedFehler(\sprintf('Seite %d: kein gültiges JSON', $nummer), previous: $e);
        }

        $daten = \is_array($json) ? ($json['data'] ?? null) : null;
        if (!\is_array($daten) || !array_is_list($daten)) {
            throw new ArbeitnowFeedFehler(\sprintf('Seite %d: Antwort ohne Liste „data“', $nummer));
        }

        return array_values(array_filter($daten, \is_array(...)));
    }
}
