<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

use App\Entity\Anzeige;
use App\Entity\Sichtung;
use App\Entity\StellenOrt;

/**
 * Eine gescheiterte Sichtung, wie die Seite Sichtungen sie zeigt.
 */
final readonly class Sichtungszeile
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
