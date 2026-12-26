<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;

/**
 * Geocoder ohne Netz und Cache: liefert ein vorgegebenes Ergebnis (oder eines je Ort aus $nachOrt) und merkt sich die
 * Anfragen, die weltweiten in $weltweit. Mit $scheitertAbAnfrage scheitert er ab einer bestimmten Anfrage.
 */
final class GeocoderAttrappe implements Geocoder
{
    /** @var list<string> */
    public array $anfragen = [];

    /** @var list<string> die Anfragen mit `weltweit: true` */
    public array $weltweit = [];

    public Geocodierung $ergebnis;

    /** Ab dieser Anfrage (gezählt ab 1) wirft geocode() eine RuntimeException; null: nie */
    public ?int $scheitertAbAnfrage = null;

    /**
     * @param array<int|string, Geocodierung> $nachOrt Ergebnis je Anfrage (eine PLZ wird als Schlüssel zur Zahl); andere
     *                                                 Anfragen bekommen $ergebnis
     */
    public function __construct(?Geocodierung $ergebnis = null, public array $nachOrt = [])
    {
        $this->ergebnis = $ergebnis ?? Geocodierung::keinTreffer();
    }

    public function geocode(string $anfrage, bool $weltweit = false): Geocodierung
    {
        $this->anfragen[] = $anfrage;
        if (null !== $this->scheitertAbAnfrage && \count($this->anfragen) >= $this->scheitertAbAnfrage) {
            throw new \RuntimeException('Geocoder gescheitert');
        }
        if ($weltweit) {
            $this->weltweit[] = $anfrage;
        }

        return $this->nachOrt[$anfrage] ?? $this->ergebnis;
    }
}
