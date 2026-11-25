<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wo gearbeitet wird. „Homeoffice möglich“ heißt, dass die Quelle nicht zwischen remote
 * und hybrid unterscheidet (z. B. die BA mit `homeofficemoeglich: true`).
 */
enum Arbeitsmodell: string
{
    case Remote = 'remote';
    case Hybrid = 'hybrid';
    case HomeofficeMoeglich = 'homeoffice_moeglich';
    case VorOrt = 'vor_ort';
    case Unbekannt = 'unbekannt';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Remote => 'remote',
            self::Hybrid => 'hybrid',
            self::HomeofficeMoeglich => 'Homeoffice möglich',
            self::VorOrt => 'vor Ort',
            self::Unbekannt => 'unbekannt',
        };
    }
}
