<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Schickt einen LLM-Call an den Anbieter (ADR 0005: Anthropic-API). Kennt weder Tageslimit noch
 * Protokoll; beides erledigt Llm, über das alle Aufrufer gehen.
 */
interface LlmAnbieter
{
    /**
     * Ob ein API-Key gesetzt ist; ohne ihn findet kein Call statt.
     */
    public function istEingerichtet(): bool;

    /**
     * Das eingestellte Modell (LLM_MODELL).
     */
    public function modell(): string;

    /**
     * @throws LlmFehler wenn keine brauchbare Antwort kam
     */
    public function anfragen(LlmAnfrage $anfrage): LlmAntwort;

    /**
     * Prüft einen API-Key, bevor er gespeichert wird (ADR 0006, K4): ein Abruf, der nichts kostet und kein Token
     * verbraucht. Zählt nicht ins Tageslimit und wird nicht als Verbrauch protokolliert.
     *
     * @throws LlmFehler wenn der Anbieter den Key ablehnt (Grund Zugang) oder nicht erreichbar ist; die Meldung nennt
     *                   den Key nie
     */
    public function keyPruefen(#[\SensitiveParameter] string $apiKey): void;
}
