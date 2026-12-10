<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Stündliches Nachholen fehlender Bewertungen (Konzept § 3 „Bewerten und Nachholen“): Der Scheduler reicht sie an
 * den Worker weiter, der Treffer ohne Bewertung bewertet, älteste zuerst, solange das Tageslimit reicht.
 */
final readonly class BewertungenNachholen
{
}
