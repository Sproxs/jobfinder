<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;

/**
 * Eine Auswahl der Bewerbungsadresse, die aussteht (Korrektur zu #300): an welcher Anzeige, mit welchem Ergebnis des
 * Abrufs und für welchen Treffer (dessen Konto den Weg bestimmt).
 */
final readonly class OffeneAdressauswahl
{
    public function __construct(
        public Anzeige $anzeige,
        public Originalanzeige $originalanzeige,
        /** Der Treffer, für den sie läuft; verwaist ein anderer, der sie übernehmen kann */
        public Sichtung $sichtung,
        /** Der bisherige Treffer ist gelöscht oder sein Konto nicht mehr freigegeben; $sichtung übernimmt */
        public bool $verwaist = false,
    ) {
    }
}
