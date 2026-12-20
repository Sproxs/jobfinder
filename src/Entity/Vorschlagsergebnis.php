<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wie ein Admin über einen Vorschlag zum Trennen entschieden hat (Konzept § 4.4 Punkt 3, § 5). Ein offener Vorschlag
 * hat kein Ergebnis.
 */
enum Vorschlagsergebnis: string
{
    case Getrennt = 'getrennt';
    case Abgelehnt = 'abgelehnt';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Getrennt => 'getrennt',
            self::Abgelehnt => 'abgelehnt',
        };
    }
}
