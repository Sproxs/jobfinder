<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Art eines Termins (Glossar „Termin“, Konzept § 4.11).
 */
enum TerminArt: string
{
    case Gespraech = 'gespraech';
    case Frist = 'frist';
    case Nachfassen = 'nachfassen';
    case Sonstiges = 'sonstiges';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Gespraech => 'Gespräch',
            self::Frist => 'Frist',
            self::Nachfassen => 'Nachfassen',
            self::Sonstiges => 'Sonstiges',
        };
    }
}
