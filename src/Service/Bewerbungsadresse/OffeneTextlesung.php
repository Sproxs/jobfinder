<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;

/**
 * Ein Lesen des Anzeigentexts durch die KI, das aussteht (#326): an welcher Anzeige und für welchen Treffer (dessen Konto
 * den Weg bestimmt).
 */
final readonly class OffeneTextlesung
{
    public function __construct(
        public Anzeige $anzeige,
        public Textlesung $textlesung,
        /** Der Treffer, für den sie läuft; verwaist ein anderer, der sie übernehmen kann */
        public Sichtung $sichtung,
        /** Der bisherige Treffer ist gelöscht oder sein Konto nicht mehr freigegeben; $sichtung übernimmt */
        public bool $verwaist = false,
    ) {
    }
}
