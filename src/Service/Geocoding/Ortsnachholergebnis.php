<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

/**
 * Was ein Lauf des Nachhol-Jobs geschafft hat (#245). Gezählt werden Orte (gleiches Label, gleiche PLZ, gleiche
 * Suche), nicht einzelne Orte von Stellen; derselbe Ort an mehreren Stellen zählt einmal.
 */
final readonly class Ortsnachholergebnis
{
    public function __construct(
        /** Orte, für die Nominatim angefragt wurde (mindestens eine Anfrage nicht aus dem Ortscache) */
        public int $versucht,
        /** Orte, die Koordinaten bekommen haben, auch solche, die der Ortscache schon kannte */
        public int $mitKoordinaten,
        /** angefragte Orte, für die keine Suche etwas fand; sie gelten weiter als im Umkreis */
        public int $ohneTreffer,
        /** angefragte Orte, deren Geocoding technisch scheiterte; der nächste Lauf versucht sie erneut */
        public int $gescheitert,
        /** Orte, die wegen des Limits auf den nächsten Lauf warten */
        public int $verschoben,
    ) {
    }
}
