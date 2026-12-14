<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\KiFreigabeAnfrage;

/**
 * Was der Jobsuchende zur Anfrage einer KI-Freigabe sieht (#197): ob er anfragen kann, und seine offene oder
 * abgelehnte Anfrage.
 */
final readonly class KiFreigabeAnfrageStand
{
    public function __construct(
        /** Ob der Knopf „KI-Freigabe anfragen“ erscheint */
        public bool $kannAnfragen,
        /** Offene oder abgelehnte Anfrage; null ohne */
        public ?KiFreigabeAnfrage $anfrage,
    ) {
    }

    public function istOffen(): bool
    {
        return null !== $this->anfrage && $this->anfrage->istOffen();
    }

    public function istAbgelehnt(): bool
    {
        return null !== $this->anfrage && $this->anfrage->istAbgelehnt();
    }
}
