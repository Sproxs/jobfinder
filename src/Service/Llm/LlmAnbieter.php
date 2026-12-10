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
}
