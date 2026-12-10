<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Einen Treffer bewerten (Pipeline-Schritt 5, Konzept § 3 „Bewerten und Nachholen“): geht an den Worker, wenn eine
 * Sichtung zum Treffer wird und noch keine Bewertung hat. Trägt nur die ID der Sichtung; der Handler bewertet nur,
 * wenn sie dann noch keine Bewertung hat, deshalb erzeugt eine wiederholte Zustellung keine zweite.
 */
final readonly class TrefferBewerten
{
    public function __construct(public int $sichtungId)
    {
    }
}
