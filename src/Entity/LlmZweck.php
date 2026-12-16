<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wofür ein LLM-Call gemacht wurde (Konzept § 4.6, „Verbrauch“). Das Tageslimit gilt für alle Zwecke zusammen,
 * außer für Anschreiben: Sie haben ein eigenes Tageslimit und laufen nur mit dem eigenen API-Key (Konzept § 4.11).
 */
enum LlmZweck: string
{
    /** Einen Treffer gegen das Kandidatenprofil bewerten (#88) */
    case Bewerten = 'bewerten';
    /** Eine manuell hinzugefügte Stelle vorausfüllen (Konzept § 4.3) */
    case Vorausfuellen = 'vorausfuellen';
    /** Kurze Testanfrage von `app:llm:probe` */
    case Probe = 'probe';
    /** Einen Anschreiben-Entwurf zu einem Treffer schreiben (Konzept § 4.11, #215) */
    case Anschreiben = 'anschreiben';
    /** Ein Anschreiben per Anweisung überarbeiten (Konzept § 4.11, #216) */
    case Ueberarbeiten = 'ueberarbeiten';

    /**
     * Zwecke mit eigenem Tageslimit (LLM_TAGESLIMIT_ANSCHREIBEN), die nur mit dem eigenen API-Key laufen, nie über
     * die KI-Freigabe (Konzept § 4.11).
     *
     * @return list<self>
     */
    public static function fuerAnschreiben(): array
    {
        return [self::Anschreiben, self::Ueberarbeiten];
    }

    public function istFuerAnschreiben(): bool
    {
        return \in_array($this, self::fuerAnschreiben(), true);
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bewerten => 'Bewerten',
            self::Vorausfuellen => 'Vorausfüllen',
            self::Probe => 'Testanfrage',
            self::Anschreiben => 'Anschreiben',
            self::Ueberarbeiten => 'Anschreiben überarbeiten',
        };
    }
}
