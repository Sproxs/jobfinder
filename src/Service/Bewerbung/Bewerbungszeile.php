<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Sichtung;
use App\Entity\Stellenansicht;
use App\Entity\Termin;

/**
 * Eine Zeile der Bewerbungsübersicht (#214): der Treffer, die Stelle, wie der Jobsuchende sie sieht, der nächste
 * Termin (Datum ab heute) und ob Funkstille besteht.
 */
final readonly class Bewerbungszeile
{
    public function __construct(
        public Sichtung $sichtung,
        public Stellenansicht $stelle,
        public ?Termin $naechsterTermin,
        public bool $funkstille,
    ) {
    }
}
