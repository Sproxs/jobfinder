<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Anzeige;
use App\Entity\Sichtung;
use App\Entity\StellenOrt;

/**
 * Ein Treffer, wie die Trefferliste ihn zeigt.
 */
final readonly class Trefferzeile
{
    /**
     * @param StellenOrt|null $naechsterOrt nächstgelegener Ort (ohne Entfernung der erste), null ohne Ort
     * @param int             $weitereOrte  Zahl der übrigen Orte der Stelle
     * @param list<Anzeige>   $anzeigen     eine aktive Anzeige pro Quelle, mit Link
     */
    public function __construct(
        public Sichtung $sichtung,
        public ?StellenOrt $naechsterOrt,
        public int $weitereOrte,
        public array $anzeigen,
    ) {
    }
}
