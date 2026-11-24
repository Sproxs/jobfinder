<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;

/**
 * Geocoder ohne Netz und Cache: liefert ein vorgegebenes Ergebnis und merkt sich die Anfragen.
 */
final class GeocoderAttrappe implements Geocoder
{
    /** @var list<string> */
    public array $anfragen = [];

    public Geocodierung $ergebnis;

    public function __construct(?Geocodierung $ergebnis = null)
    {
        $this->ergebnis = $ergebnis ?? Geocodierung::keinTreffer();
    }

    public function geocode(string $anfrage): Geocodierung
    {
        $this->anfragen[] = $anfrage;

        return $this->ergebnis;
    }
}
