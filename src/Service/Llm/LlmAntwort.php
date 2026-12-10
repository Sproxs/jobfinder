<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Die Antwort eines LLM-Calls als JSON-Objekt nach dem Schema der Anfrage, dazu der Verbrauch.
 *
 * Dass die Antwort syntaktisch ein JSON-Objekt ist, ist geprüft; ob die Werte fachlich passen
 * (z. B. Score 0–100), prüft der Aufrufer.
 */
final readonly class LlmAntwort
{
    /**
     * @param array<string, mixed> $daten
     */
    public function __construct(
        public array $daten,
        public Tokenverbrauch $verbrauch,
    ) {
    }
}
