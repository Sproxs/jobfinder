<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Ob eine Anzeige nach Gehaltswunsch oder Startdatum fragt (Konzept § 4.12, „Gehaltswunsch und Startdatum“, #302).
 * Das entscheidet die schreibende KI (`prompts/bewerbung-mail.md`) und meldet es in ihrem Ergebnis
 * (`fragt_gehaltswunsch`, `fragt_startdatum`; Entscheidung des PO vom 30.12.2026, Korrektur zu #302). Feste Regeln
 * ohne LLM gibt es dafür nicht mehr.
 *
 * Die Meldung entscheidet, ob Gehaltswunsch und Startdatum an die Prüfung gehen und ob eine fehlende Angabe ein Grund
 * zu warten ist. Meldet die KI keine Nachfrage, obwohl die Anzeige fragt, bekommt die zweite KI „(nicht gefragt)“ und
 * soll das als „Verlangtes fehlt“ melden (prompts/bewerbung-pruefen.md); dann schreibt die KI einmal neu.
 */
final readonly class VerlangteAngaben
{
    public function __construct(
        public bool $gehaltswunsch,
        public bool $startdatum,
    ) {
    }

    /**
     * Die Meldung aus der Antwort der schreibenden KI; null, wenn eins der beiden Felder fehlt oder kein Wahrheitswert
     * ist (dann ist die Antwort unbrauchbar).
     *
     * @param array<string, mixed> $daten
     */
    public static function ausAntwort(array $daten): ?self
    {
        $gehalt = $daten['fragt_gehaltswunsch'] ?? null;
        $start = $daten['fragt_startdatum'] ?? null;

        return \is_bool($gehalt) && \is_bool($start) ? new self($gehalt, $start) : null;
    }
}
