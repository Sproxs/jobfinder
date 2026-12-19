<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use App\Service\Warten;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Suche von Adzuna über HTTP, immer für Deutschland (`de`) und die erste Seite.
 *
 * `app_id` und `app_key` sind Secrets und gehen als Query-Parameter mit (so verlangt es Adzuna). Der HTTP-Client
 * schreibt die URL ins Log; dort maskiert sie der AdzunaZugangMaskierenProcessor. Zwischen zwei Anfragen liegt ein
 * Mindestabstand (ADZUNA_ABSTAND_SEKUNDEN, Standard 3 Sekunden; gilt pro Prozess).
 */
#[AsAlias(AdzunaSuche::class)]
final class HttpAdzunaSuche implements AdzunaSuche
{
    private const string URL = 'https://api.adzuna.com/v1/api/jobs/de/search/1';
    private const int TIMEOUT_SEKUNDEN = 20;

    private ?float $letzteAnfrage = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $uhr,
        #[Autowire(env: 'ADZUNA_APP_ID')]
        private readonly string $appId,
        #[Autowire(env: 'ADZUNA_APP_KEY')]
        private readonly string $appKey,
        #[Autowire(env: 'float:ADZUNA_ABSTAND_SEKUNDEN')]
        private readonly float $abstandSekunden = 3.0,
    ) {
        if ($abstandSekunden < 0) {
            throw new \InvalidArgumentException(\sprintf('ADZUNA_ABSTAND_SEKUNDEN darf nicht negativ sein, nicht %s.', $abstandSekunden));
        }
    }

    public function istEingerichtet(): bool
    {
        return '' !== trim($this->appId) && '' !== trim($this->appKey);
    }

    public function suche(AdzunaAbfrage $abfrage): AdzunaAntwort
    {
        if (!$this->istEingerichtet()) {
            throw new AdzunaZugangFehlt();
        }

        if (null !== $this->letzteAnfrage) {
            Warten::bis($this->uhr, $this->letzteAnfrage + $this->abstandSekunden);
        }
        $this->letzteAnfrage = Warten::sekunden($this->uhr);

        $parameter = ['app_id' => trim($this->appId), 'app_key' => trim($this->appKey)]
            + $abfrage->parameter()
            + ['content-type' => 'application/json'];
        $antwort = $this->httpClient->request('GET', self::URL.'?'.http_build_query($parameter, encoding_type: \PHP_QUERY_RFC3986), [
            'timeout' => self::TIMEOUT_SEKUNDEN,
        ]);

        return new AdzunaAntwort($antwort->getStatusCode(), $antwort->getContent(false));
    }
}
