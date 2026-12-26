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

    /**
     * Ob die Angabe unterscheidet, wo gearbeitet wird: remote, hybrid oder vor Ort. „Homeoffice möglich“ und
     * „unbekannt“ sind ungenau; eine genaue Angabe aus einer Mail ersetzt sie für ihren Empfänger (Konzept § 4.4, #293).
     */
    public function istGenau(): bool
    {
        return \in_array($this, [self::Remote, self::Hybrid, self::VorOrt], true);
    }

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
