<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wofür ein LLM-Call gemacht wurde (Konzept § 4.6, „Verbrauch“). Das Tageslimit gilt für alle Zwecke zusammen.
 */
enum LlmZweck: string
{
    /** Einen Treffer gegen das Kandidatenprofil bewerten (#88) */
    case Bewerten = 'bewerten';
    /** Eine manuell hinzugefügte Stelle vorausfüllen (Konzept § 4.3) */
    case Vorausfuellen = 'vorausfuellen';
    /** Kurze Testanfrage von `app:llm:probe` */
    case Probe = 'probe';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bewerten => 'Bewerten',
            self::Vorausfuellen => 'Vorausfüllen',
            self::Probe => 'Testanfrage',
        };
    }
}
