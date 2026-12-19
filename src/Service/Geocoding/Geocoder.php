<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

/**
 * Löst einen Ortsnamen oder eine PLZ in Deutschland in Koordinaten auf, mit `weltweit` auch außerhalb Deutschlands
 * (nur für Orte von Arbeitnow-Anzeigen, Konzept § 4.3).
 *
 * Wirft nie: Kein Treffer und technische Fehler ergeben eine unbekannte Geocodierung.
 */
interface Geocoder
{
    public function geocode(string $anfrage, bool $weltweit = false): Geocodierung;
}
