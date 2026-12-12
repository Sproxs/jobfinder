<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Ob für einen Jobsuchenden LLM-Calls möglich sind (ADR 0006): nur mit eigenem, gültigem und entschlüsselbarem
 * API-Key. In jedem anderen Zustand findet für ihn kein Call statt.
 */
enum ApiKeyZustand: string
{
    /** Ein Key ist hinterlegt, Anthropic hat ihn nicht abgewiesen und er lässt sich entschlüsseln */
    case Bereit = 'bereit';
    /** Kein Key hinterlegt (oder gelöscht) */
    case Fehlt = 'fehlt';
    /** Anthropic hat den Key mit 401/403 abgewiesen (K5) */
    case Ungueltig = 'ungueltig';
    /** Der gespeicherte Key lässt sich nicht entschlüsseln, z. B. mit einem anderen LLM_KEY_SCHLUESSEL (Q6) */
    case NeuEingeben = 'neu_eingeben';

    public function istBereit(): bool
    {
        return self::Bereit === $this;
    }

    /**
     * Zustand in einem Wort für die Übersicht zum eigenen Konto (Konzept § 4.1): hinterlegt, fehlt oder ungültig.
     * Ein nicht entschlüsselbarer Key gilt wie ein ungültiger (Q6).
     */
    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bereit => 'hinterlegt',
            self::Fehlt => 'fehlt',
            self::Ungueltig, self::NeuEingeben => 'ungültig',
        };
    }

    /**
     * Hinweis für den Jobsuchenden, warum nicht bewertet wird; leer, wenn alles bereit ist. Nennt nie den Key.
     */
    public function hinweis(): string
    {
        return match ($this) {
            self::Bereit => '',
            self::Fehlt => 'Kein API-Key hinterlegt: Ohne eigenen Key wird nicht bewertet. Hinterlegen in den Einstellungen.',
            self::Ungueltig => 'API-Key ungültig: Anthropic hat ihn abgewiesen. Bitte in den Einstellungen einen neuen hinterlegen.',
            self::NeuEingeben => 'API-Key ungültig: Der gespeicherte Key lässt sich nicht mehr entschlüsseln. Bitte in den Einstellungen neu eingeben.',
        };
    }

    /**
     * Kurzer Hinweis an Stelle von „noch nicht bewertet“ in Trefferliste und Detailansicht (Konzept § 4.7); null,
     * wenn bewertet wird. Ein nicht entschlüsselbarer Key gilt dort wie ein ungültiger (Q6).
     */
    public function bewertungAus(): ?string
    {
        return match ($this) {
            self::Bereit => null,
            self::Fehlt => 'Bewertung aus: kein API-Key hinterlegt',
            self::Ungueltig, self::NeuEingeben => 'Bewertung aus: API-Key ungültig',
        };
    }
}
