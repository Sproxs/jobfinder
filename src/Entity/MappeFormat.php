<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Format, in dem eine Bewerbungsmappe heruntergeladen wurde (Konzept § 4.11, #217).
 */
enum MappeFormat: string
{
    case Pdf = 'pdf';
    case Zip = 'zip';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Pdf => 'PDF',
            self::Zip => 'ZIP',
        };
    }
}
