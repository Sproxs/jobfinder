<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Service\Llm\ApiKeyZustand;
use App\Service\Status\LlmVerbrauchstabelle;

/**
 * Übersicht zum eigenen Konto in den Einstellungen (Konzept § 4.1, ADR 0007, E4): welche API-Aufrufe für den
 * Jobsuchenden stattfinden. Enthält nur seine eigenen LLM-Calls und die Quellenläufe seiner eigenen Abfragen.
 */
final readonly class Kontouebersicht
{
    /**
     * @param list<EigenerQuellenLauf> $quellenlaeufe neueste zuerst
     */
    public function __construct(
        public ApiKeyZustand $apiKey,
        /** LLM_MODELL */
        public string $modell,
        /** Eigener Wert, sonst LLM_TAGESLIMIT */
        public int $tageslimit,
        /** Eigene Calls heute (Kalendertag Europe/Berlin, alle Zwecke) */
        public int $callsHeute,
        /** Eigene Calls und Tokens heute und in den letzten 30 Tagen je Zweck */
        public LlmVerbrauchstabelle $llmVerbrauch,
        /** Ob aus den eigenen aktiven Suchprofilen überhaupt eine Abfrage entsteht */
        public bool $hatAbfragen,
        public array $quellenlaeufe,
    ) {
    }

    public function tageslimitErreicht(): bool
    {
        return $this->callsHeute >= $this->tageslimit;
    }
}
