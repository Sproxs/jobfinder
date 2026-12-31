<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Ansicht der Seite „Bewerbungen“ (#329, Konzept § 4.11): Karten (Standard, wie seit #214) oder Tabelle.
 */
enum Bewerbungsansicht: string
{
    case Karten = 'karten';
    case Tabelle = 'tabelle';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Karten => 'Karten',
            self::Tabelle => 'Tabelle',
        };
    }
}
