<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wie sicher sich das LLM bei einer Bewertung ist (Konzept § 4.6). „Niedrig“ vor allem, wenn nur ein
 * Ausschnitt der Anzeige vorliegt (Alert-Mails, Adzuna).
 */
enum Konfidenz: string
{
    case Niedrig = 'niedrig';
    case Mittel = 'mittel';
    case Hoch = 'hoch';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Niedrig => 'niedrig',
            self::Mittel => 'mittel',
            self::Hoch => 'hoch',
        };
    }
}
