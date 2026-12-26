<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Eine Funktion, die ein Admin in einer KI-Freigabe einzeln freigibt und der der Jobsuchende einzeln zustimmt (ADR 0008,
 * Entscheidungen des PO vom 26.12.2026, #287). Anschreiben kommen mit #288 dazu.
 */
enum KiFunktion: string
{
    /** Bewerten, Nachholen, „ältere Treffer bewerten“ und „neu bewerten“ */
    case Bewerten = 'bewerten';
    /** „Vorausfüllen“ beim Hinzufügen einer Stelle (Text und URL) */
    case Vorausfuellen = 'vorausfuellen';

    /**
     * Die Funktion, unter die ein LLM-Call fällt; null für Zwecke, die nicht über eine einzelne Funktion laufen (die
     * Testanfrage läuft über jede aktive Funktion, Anschreiben nie über die Freigabe).
     */
    public static function fuerZweck(LlmZweck $zweck): ?self
    {
        return match ($zweck) {
            LlmZweck::Bewerten => self::Bewerten,
            LlmZweck::Vorausfuellen => self::Vorausfuellen,
            LlmZweck::Probe, LlmZweck::Anschreiben, LlmZweck::Ueberarbeiten => null,
        };
    }

    /**
     * Die Funktionen aus Formularwerten; unbekannte Werte fallen weg, die Reihenfolge ist die der Fälle.
     *
     * @param array<mixed> $werte
     *
     * @return list<self>
     */
    public static function ausWerten(array $werte): array
    {
        return array_values(array_filter(self::cases(), static fn (self $funktion): bool => \in_array($funktion->value, $werte, true)));
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bewerten => 'Bewerten',
            self::Vorausfuellen => 'Vorausfüllen',
        };
    }

    /**
     * Was beschreibt, wozu die Funktion dient, für Hinweise und Mails.
     */
    public function beschreibung(): string
    {
        return match ($this) {
            self::Bewerten => 'Der Jobfinder bewertet deine neuen Treffer.',
            self::Vorausfuellen => 'Der Jobfinder füllt beim Hinzufügen einer Stelle das Formular vor.',
        };
    }

    /**
     * Welche Daten dafür über das Anthropic-Konto des Betreibers an Anthropic gehen (Hinweis zur Datenweitergabe).
     */
    public function daten(): string
    {
        return match ($this) {
            self::Bewerten => 'dein Lebenslauf, deine Prioritäten und die Stelle',
            self::Vorausfuellen => 'nur der Text der Anzeige oder der abgerufenen Seite',
        };
    }

    /**
     * Die Funktionen als Aufzählung ihrer Bezeichnungen: „Bewerten und Vorausfüllen“.
     *
     * @param list<self> $funktionen
     */
    public static function aufzaehlen(array $funktionen): string
    {
        $namen = array_map(static fn (self $funktion): string => $funktion->bezeichnung(), $funktionen);
        $letzte = array_pop($namen);

        return [] === $namen ? (string) $letzte : implode(', ', $namen).' und '.$letzte;
    }
}
