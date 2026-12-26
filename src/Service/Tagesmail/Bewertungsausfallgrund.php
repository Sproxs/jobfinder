<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Warum die KI-Bewertung ausfällt, wie die Tagesmail es nennt (Konzept § 4.8, #265). Nennt nie den Key.
 */
enum Bewertungsausfallgrund: string
{
    /** Anthropic hat den eigenen Key mit 401/403 abgewiesen */
    case KeyUngueltig = 'key_ungueltig';
    /** Der eigene Key lässt sich nicht entschlüsseln */
    case KeyNeuEingeben = 'key_neu_eingeben';
    /** Der letzte Call über den Key, über den die Calls laufen, wurde wegen aufgebrauchtem Guthaben abgelehnt (#285) */
    case GuthabenAufgebraucht = 'guthaben_aufgebraucht';
    /** Das Tageslimit des Wegs, über den bewertet wird, ist heute erreicht */
    case TageslimitErreicht = 'tageslimit_erreicht';
    /** Die KI-Freigabe ruht, weil der Key des Betreibers fehlt oder ungültig ist */
    case FreigabeRuht = 'freigabe_ruht';
    /** Kein erkennbarer Grund, etwa ein gestörter Worker oder Fehler des Anbieters */
    case Unbekannt = 'unbekannt';

    public function text(): string
    {
        return match ($this) {
            self::KeyUngueltig => 'Dein API-Key ist ungültig. Anthropic hat ihn abgewiesen; hinterlege in den Einstellungen einen neuen.',
            self::KeyNeuEingeben => 'Dein API-Key muss neu eingegeben werden. Der gespeicherte Key lässt sich nicht mehr entschlüsseln.',
            self::GuthabenAufgebraucht => 'Das Guthaben bei Anthropic ist aufgebraucht. Bis es aufgeladen ist, wird es stündlich erneut versucht.',
            self::TageslimitErreicht => 'Das Tageslimit für die KI ist erreicht. Die übrigen Treffer werden an den nächsten Tagen bewertet.',
            self::FreigabeRuht => 'Die KI über den Betreiber ruht, weil sein API-Key fehlt oder ungültig ist. Du kannst in den Einstellungen einen eigenen API-Key hinterlegen.',
            self::Unbekannt => 'Bewertung gerade nicht möglich.',
        };
    }

    /**
     * Abschnitt der Einstellungen, zu dem der Link der Mail führt.
     */
    public function abschnitt(): string
    {
        return match ($this) {
            self::TageslimitErreicht => 'tageslimit',
            self::FreigabeRuht => 'ki-freigabe',
            default => 'api-key',
        };
    }
}
