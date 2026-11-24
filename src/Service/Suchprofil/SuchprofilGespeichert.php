<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

use App\Entity\Suchprofil;

/**
 * Ergebnis des Speicherns. Ein technischer Fehler beim Geocoding verhindert das Speichern nicht,
 * der Ort bleibt dann ohne Koordinaten, bis erneut gespeichert wird.
 */
final readonly class SuchprofilGespeichert
{
    public function __construct(
        public Suchprofil $suchprofil,
        public bool $ortFehler,
    ) {
    }
}
