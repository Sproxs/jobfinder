<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Geocoding\Geocodierung;

/**
 * Ergebnis von KandidatenprofilBearbeitung::speichern().
 */
final readonly class KandidatenprofilGespeichert
{
    /**
     * @param Geocodierung|null $wohnort           Ergebnis für den Wohnort; null, wenn kein Wohnort angegeben ist
     * @param bool              $wohnortGeaendert  ob sich Label oder Koordinaten des Wohnorts geändert haben
     * @param bool              $inhaltGespeichert false, wenn Lebenslauf und Prioritäten wegen einer Sperre
     *                                             (KandidatenprofilSperre) unberührt blieben
     */
    public function __construct(
        public ?Geocodierung $wohnort,
        public bool $wohnortGeaendert,
        public bool $inhaltGespeichert = true,
    ) {
    }
}
