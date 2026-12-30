<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Der Versand automatischer Bewerbungen eines Kontos (Glossar „Probelauf“, Konzept § 4.12, #303): Aus (Standard),
 * Probelauf (jede Bewerbung geht an die eigene Adresse) oder Echt (an die Bewerbungsadresse der Firma).
 */
enum Versandmodus: string
{
    case Aus = 'aus';
    case Probelauf = 'probelauf';
    case Echt = 'echt';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Aus => 'Aus',
            self::Probelauf => 'Probelauf',
            self::Echt => 'Echt',
        };
    }

    public function istEingeschaltet(): bool
    {
        return self::Aus !== $this;
    }
}
