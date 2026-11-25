<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

/**
 * Ein Ort einer normalisierten Anzeige. Ohne Koordinaten ist die Entfernung unbekannt.
 */
final readonly class NormalisierterOrt
{
    public function __construct(
        public string $label,
        public ?string $plz = null,
        public ?float $lat = null,
        public ?float $lon = null,
    ) {
    }
}
