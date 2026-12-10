<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Stündliches Nachholen fehlender Bewertungen (Konzept § 3 „Bewerten und Nachholen“): Der Scheduler reicht sie an
 * den Worker weiter, der Treffer ohne Bewertung bewertet, älteste zuerst, solange das Tageslimit reicht.
 *
 * Jede Message bewertet höchstens einen Treffer und schickt für den nächsten eine neue hinterher, die sich merkt,
 * nach welchem Treffer es weitergeht. Ohne Angabe beginnt das Nachholen beim ältesten Treffer.
 */
final readonly class BewertungenNachholen
{
    public function __construct(
        /** Treffer seit der zuletzt versuchten Sichtung; null = von vorn */
        public ?\DateTimeImmutable $nachTrefferSeit = null,
        /** ID der zuletzt versuchten Sichtung; null = von vorn */
        public ?int $nachSichtungId = null,
    ) {
    }
}
