<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\StellenOrt;

/**
 * Ein Ort der Stelle mit seiner Luftlinie vom Wohnort in ganzen km; null ohne Wohnort oder Koordinaten des Orts.
 */
final readonly class OrtMitEntfernung
{
    public function __construct(
        public StellenOrt $ort,
        public ?int $entfernungKm,
    ) {
    }
}
