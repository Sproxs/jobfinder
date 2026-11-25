<?php

declare(strict_types=1);

namespace App\Service\Ba;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Jobsuche-API der BA über HTTP. Der API-Key ist öffentlich bekannt und kein Secret.
 *
 * Rate-Limits sind nicht dokumentiert, deshalb liegt zwischen zwei Anfragen ein Mindestabstand
 * (BA_ABSTAND_SEKUNDEN, Standard 1 Sekunde; gilt pro Prozess).
 */
#[AsAlias(BaJobsuche::class)]
final class HttpBaJobsuche implements BaJobsuche
{
    private const BASIS_URL = 'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/';
    private const API_KEY = 'jobboerse-jobsuche';
    private const TIMEOUT_SEKUNDEN = 20;

    private ?float $letzteAnfrage = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $uhr,
        #[Autowire(env: 'float:BA_ABSTAND_SEKUNDEN')]
        private readonly float $abstandSekunden = 1.0,
    ) {
        if ($abstandSekunden < 0) {
            throw new \InvalidArgumentException(\sprintf('BA_ABSTAND_SEKUNDEN darf nicht negativ sein, nicht %s.', $abstandSekunden));
        }
    }

    public function suche(array $parameter, string $version = 'v6'): BaAntwort
    {
        $query = http_build_query($parameter, encoding_type: \PHP_QUERY_RFC3986);

        return $this->abrufen($version.'/jobs'.('' === $query ? '' : '?'.$query));
    }

    public function details(string $referenznummer): BaAntwort
    {
        return $this->abrufen('v4/jobdetails/'.base64_encode($referenznummer));
    }

    private function abrufen(string $pfad): BaAntwort
    {
        $this->warteAufFreigabe();

        $antwort = $this->httpClient->request('GET', self::BASIS_URL.$pfad, [
            'headers' => ['X-API-Key' => self::API_KEY],
            'timeout' => self::TIMEOUT_SEKUNDEN,
        ]);

        return new BaAntwort(
            $pfad,
            $antwort->getStatusCode(),
            $antwort->getHeaders(false)['content-type'][0] ?? null,
            $antwort->getContent(false),
        );
    }

    private function warteAufFreigabe(): void
    {
        if (null !== $this->letzteAnfrage) {
            $rest = $this->abstandSekunden - ($this->jetzt() - $this->letzteAnfrage);
            if ($rest > 0) {
                $this->uhr->sleep($rest);
            }
        }

        $this->letzteAnfrage = $this->jetzt();
    }

    private function jetzt(): float
    {
        return (float) $this->uhr->now()->format('U.u');
    }
}
