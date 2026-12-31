<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Eine Funktion, die ein Admin in einer KI-Freigabe einzeln freigibt und der der Jobsuchende einzeln zustimmt (ADR 0008,
 * Entscheidungen des PO vom 26.12.2026, #287). Anschreiben (Entwerfen und Überarbeiten zusammen) kamen mit #288 dazu
 * und haben in der Freigabe ein eigenes Tageslimit.
 */
enum KiFunktion: string
{
    /** Bewerten, Nachholen, „ältere Treffer bewerten“ und „neu bewerten“ */
    case Bewerten = 'bewerten';
    /** „Vorausfüllen“ beim Hinzufügen einer Stelle (Text und URL) */
    case Vorausfuellen = 'vorausfuellen';
    /** Anschreiben entwerfen und überarbeiten (#288), mit eigenem Tageslimit und dem Modell LLM_MODELL_ANSCHREIBEN */
    case Anschreiben = 'anschreiben';

    /**
     * Die Funktion, unter die ein LLM-Call fällt; null für die Testanfrage, die über jede aktive Funktion läuft.
     */
    public static function fuerZweck(LlmZweck $zweck): ?self
    {
        return match ($zweck) {
            LlmZweck::Bewerten => self::Bewerten,
            LlmZweck::Vorausfuellen => self::Vorausfuellen,
            LlmZweck::Anschreiben, LlmZweck::Ueberarbeiten, LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen, LlmZweck::Bewerbungsadresse, LlmZweck::BewerbungsadresseText, LlmZweck::WebseiteSuchen, LlmZweck::BewerbungsadresseWebseite => self::Anschreiben,
            LlmZweck::Probe => null,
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
            self::Anschreiben => 'Anschreiben',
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
            self::Anschreiben => 'Der Jobfinder entwirft auf deinen Wunsch Anschreiben zu Treffern und überarbeitet sie nach deiner Anweisung, mit einem größeren, teureren Modell und eigenem Tageslimit.',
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
            self::Anschreiben => 'dein Lebenslauf, deine Prioritäten, dein Musteranschreiben, die Stelle und die Ansprechpartner des Treffers mit allen Angaben; beim Überarbeiten statt der Ansprechpartner der aktuelle Text und deine Anweisung',
        };
    }

    /**
     * Ob die Funktion ihr eigenes Tageslimit in der Freigabe hat (Anschreiben); die übrigen teilen sich eins.
     */
    public function hatEigenesTageslimit(): bool
    {
        return self::Anschreiben === $this;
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
