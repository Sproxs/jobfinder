<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Wie ein Start der geplanten Aufgabe ausging (#322).
 */
enum AboStartergebnis
{
    /** HTTP 200: Anthropic hat eine Sitzung der Aufgabe angelegt */
    case Gestartet;

    /** HTTP 401, 403 oder 404: Token falsch oder widerrufen, kein Zugang, Aufgabe gelöscht; das Starten wird abgeschaltet */
    case Abgelehnt;

    /** HTTP 429: Startlimit je Aufgabe oder Konto erreicht; Pause bis Retry-After */
    case Gedrosselt;

    /** Keine Verbindung, Zeitüberschreitung, HTTP 5xx: kurz warten und erneut versuchen */
    case Voruebergehend;

    /** Jede andere Antwort, etwa 400 bei pausierter Aufgabe */
    case Fehler;
}
