<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Zuordnung\NormalisierteAnzeige;

/**
 * Ergebnis von BaDetails::holen(): die normalisierten Anzeigen und was dabei übersprungen wurde.
 */
final readonly class BaDetailergebnis
{
    /**
     * @param list<NormalisierteAnzeige> $anzeigen      in der Reihenfolge der Suche, jede Referenznummer einmal
     * @param int                        $detailsGeholt neue Anzeigen, deren Details abgerufen wurden
     * @param int                        $bekannt       schon gespeicherte Anzeigen, nur aus der Suche normalisiert
     * @param int                        $uebersprungen Anzeigen ohne Ergebnis (Details nicht abrufbar, z. B. 404, oder unbrauchbar)
     * @param list<string>               $gruende       ein Grund pro übersprungener Anzeige
     */
    public function __construct(
        public array $anzeigen,
        public int $detailsGeholt,
        public int $bekannt,
        public int $uebersprungen,
        public array $gruende,
    ) {
    }
}
