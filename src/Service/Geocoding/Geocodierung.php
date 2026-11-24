<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

/**
 * Ergebnis einer Geocoding-Anfrage. Ohne Koordinaten ist der Ort unbekannt,
 * die Entfernung ist dann ebenfalls unbekannt und schließt nicht aus.
 */
final readonly class Geocodierung
{
    private function __construct(
        public ?float $lat,
        public ?float $lon,
        /** Technischer Fehler (Netz, HTTP-Status, kaputte Antwort): wird nicht gecacht. */
        public bool $istFehler,
    ) {
    }

    public static function gefunden(float $lat, float $lon): self
    {
        return new self($lat, $lon, false);
    }

    public static function keinTreffer(): self
    {
        return new self(null, null, false);
    }

    public static function fehler(): self
    {
        return new self(null, null, true);
    }

    public function istBekannt(): bool
    {
        return null !== $this->lat && null !== $this->lon;
    }
}
