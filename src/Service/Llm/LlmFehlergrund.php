<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Warum ein LLM-Call nichts Brauchbares geliefert hat.
 */
enum LlmFehlergrund: string
{
    /** Kein ANTHROPIC_API_KEY gesetzt; es fand kein Call statt */
    case NichtEingerichtet = 'nicht_eingerichtet';
    /** Keine Antwort: Verbindung gescheitert oder Zeit abgelaufen */
    case Netz = 'netz';
    /** HTTP 429: Ratenlimit des Anbieters */
    case Ratenlimit = 'ratenlimit';
    /** HTTP 5xx, auch 529 (überlastet) */
    case Serverfehler = 'serverfehler';
    /** HTTP 401 oder 403: Key ungültig oder ohne Berechtigung */
    case Zugang = 'zugang';
    /** Andere HTTP-4xx, z. B. unbekanntes Modell, ungültige Anfrage oder kein Guthaben */
    case Anfrage = 'anfrage';
    /** Das Modell hat die Antwort abgelehnt */
    case Ablehnung = 'ablehnung';
    /** Die Antwort ist an der Token-Obergrenze abgeschnitten */
    case Abgeschnitten = 'abgeschnitten';
    /** Die Antwort ist kein JSON-Objekt */
    case UngueltigeAntwort = 'ungueltige_antwort';

    /**
     * Ein vorübergehender Fehler des Anbieters (keine Verbindung, Ratenlimit, Serverfehler): Derselbe Call kann kurz
     * darauf gelingen. Alle anderen Gründe ändern sich durch Wiederholen nicht.
     */
    public function istVoruebergehend(): bool
    {
        return match ($this) {
            self::Netz, self::Ratenlimit, self::Serverfehler => true,
            default => false,
        };
    }

    /**
     * Ein Fehler, der nicht an der einzelnen Anfrage liegt, sondern an Zugang oder Aufbau der Anfrage (kein Key, Key
     * ungültig, unbekanntes Modell, kein Guthaben, Schema abgelehnt): Jeder weitere Call scheitert ebenso, bis jemand
     * die Ursache behebt.
     */
    public function betrifftJedenCall(): bool
    {
        return match ($this) {
            self::NichtEingerichtet, self::Zugang, self::Anfrage => true,
            default => false,
        };
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::NichtEingerichtet => 'LLM nicht eingerichtet',
            self::Netz => 'keine Verbindung',
            self::Ratenlimit => 'Ratenlimit des Anbieters (HTTP 429)',
            self::Serverfehler => 'Serverfehler beim Anbieter',
            self::Zugang => 'Zugang verweigert',
            self::Anfrage => 'Anfrage abgelehnt',
            self::Ablehnung => 'Antwort vom Modell abgelehnt',
            self::Abgeschnitten => 'Antwort abgeschnitten',
            self::UngueltigeAntwort => 'Antwort ist kein gültiges JSON-Objekt',
        };
    }
}
