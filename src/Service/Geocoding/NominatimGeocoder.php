<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Geocoding über die öffentliche Nominatim-Instanz der OSM Foundation.
 *
 * Nutzungsrichtlinie: https://operations.osmfoundation.org/policies/nominatim/
 * - identifizierender User-Agent (kein Standard-User-Agent einer HTTP-Bibliothek)
 * - höchstens 1 Anfrage pro Sekunde, über alle Prozesse (siehe Drossel)
 * - Ergebnisse cachen (siehe GecachterGeocoder)
 */
#[AsAlias(Geocoder::class)]
final class NominatimGeocoder implements Geocoder
{
    private const SUCH_URL = 'https://nominatim.openstreetmap.org/search';
    private const TIMEOUT_SEKUNDEN = 10;

    private readonly string $userAgent;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Drossel $drossel,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'NOMINATIM_USER_AGENT')]
        string $userAgent,
    ) {
        $userAgent = trim($userAgent);
        if ('' === $userAgent) {
            throw new \InvalidArgumentException('NOMINATIM_USER_AGENT darf nicht leer sein (Nominatim-Nutzungsrichtlinie).');
        }
        $this->userAgent = $userAgent;
    }

    public function geocode(string $anfrage): Geocodierung
    {
        if (!$this->drossel->warteAufFreigabe()) {
            $this->logger->warning('Nominatim-Drossel: keine Freigabe innerhalb von {sekunden} s für „{anfrage}“', [
                'anfrage' => $anfrage,
                'sekunden' => Drossel::HOECHSTWARTEZEIT_SEKUNDEN,
            ]);

            return Geocodierung::fehler();
        }

        try {
            $antwort = $this->httpClient->request('GET', self::SUCH_URL, [
                'query' => [
                    'q' => $anfrage,
                    'format' => 'jsonv2',
                    'countrycodes' => 'de',
                    'limit' => 1,
                ],
                'headers' => [
                    'User-Agent' => $this->userAgent,
                    'Accept-Language' => 'de',
                ],
                'timeout' => self::TIMEOUT_SEKUNDEN,
            ]);
            $inhalt = $antwort->getContent();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Nominatim nicht erreichbar für „{anfrage}“: {fehler}', [
                'anfrage' => $anfrage,
                'fehler' => $e->getMessage(),
            ]);

            return Geocodierung::fehler();
        }

        return $this->auswerten($anfrage, $inhalt);
    }

    private function auswerten(string $anfrage, string $inhalt): Geocodierung
    {
        try {
            $treffer = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->unerwartet($anfrage, 'kein gültiges JSON');
        }

        if (!\is_array($treffer) || !array_is_list($treffer)) {
            return $this->unerwartet($anfrage, 'keine Trefferliste');
        }

        if ([] === $treffer) {
            return Geocodierung::keinTreffer();
        }

        $erster = $treffer[0];
        if (!\is_array($erster) || !is_numeric($erster['lat'] ?? null) || !is_numeric($erster['lon'] ?? null)) {
            return $this->unerwartet($anfrage, 'Treffer ohne Koordinaten');
        }

        return Geocodierung::gefunden((float) $erster['lat'], (float) $erster['lon']);
    }

    private function unerwartet(string $anfrage, string $grund): Geocodierung
    {
        $this->logger->warning('Unerwartete Nominatim-Antwort für „{anfrage}“: {grund}', [
            'anfrage' => $anfrage,
            'grund' => $grund,
        ]);

        return Geocodierung::fehler();
    }
}
