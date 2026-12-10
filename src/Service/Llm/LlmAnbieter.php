<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Schickt einen LLM-Call an den Anbieter (ADR 0005: Anthropic-API). Kennt weder API-Keys der Jobsuchenden noch
 * Tageslimit noch Protokoll; das erledigt Llm, über das alle Aufrufer gehen, und gibt bei jedem Call den Key des
 * Jobsuchenden mit, für den er stattfindet (ADR 0006).
 */
interface LlmAnbieter
{
    /**
     * Das eingestellte Modell (LLM_MODELL).
     */
    public function modell(): string;

    /**
     * @param string $apiKey der entschlüsselte Key des Jobsuchenden der Anfrage, nur für diesen Call
     *
     * @throws LlmFehler wenn keine brauchbare Antwort kam; die Meldung nennt den Key nie
     */
    public function anfragen(LlmAnfrage $anfrage, #[\SensitiveParameter] string $apiKey): LlmAntwort;

    /**
     * Prüft einen API-Key, bevor er gespeichert wird (ADR 0006, K4): ein Abruf, der nichts kostet und kein Token
     * verbraucht. Zählt nicht ins Tageslimit und wird nicht als Verbrauch protokolliert.
     *
     * @throws LlmFehler wenn der Anbieter den Key ablehnt (Grund Zugang) oder nicht erreichbar ist; die Meldung nennt
     *                   den Key nie
     */
    public function keyPruefen(#[\SensitiveParameter] string $apiKey): void;
}
