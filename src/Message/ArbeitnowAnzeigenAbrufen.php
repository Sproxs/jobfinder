<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Schritt 2 eines Arbeitnow-Laufs: den Feed blättern, passende Anzeigen normalisieren, ihre Orte weltweit geocodieren,
 * Stellen zuordnen und den Quellenlauf abschließen.
 */
final readonly class ArbeitnowAnzeigenAbrufen implements QuellenLaufNachricht
{
    public function __construct(public int $quellenLaufId)
    {
    }

    public function quellenLaufId(): int
    {
        return $this->quellenLaufId;
    }
}
