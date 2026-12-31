<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Zufallszahlen für die Versandzeiten (#333); in Tests festgelegt.
 */
interface Zufall
{
    /**
     * Eine gleichverteilte ganze Zahl von $min bis $max (beide eingeschlossen).
     */
    public function zwischen(int $min, int $max): int;
}
