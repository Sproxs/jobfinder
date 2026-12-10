<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Service\Llm\ApiKeyZustand;

/**
 * LLM-Verbrauch für die Statusseite (Konzept § 4.6, § 4.7): Calls und Tokens heute und in den letzten
 * 30 Tagen je Zweck (alle Jobsuchenden zusammen), dazu Modell sowie API-Key und Tageslimit des angemeldeten
 * Jobsuchenden (ADR 0006).
 */
final readonly class LlmUebersicht
{
    /**
     * @param list<LlmZweckzeile> $zeilen nur Zwecke mit Calls in den letzten 30 Tagen, in der Reihenfolge von LlmZweck
     */
    public function __construct(
        /** API-Key des angemeldeten Jobsuchenden */
        public ApiKeyZustand $apiKey,
        /** LLM_MODELL */
        public string $modell,
        /** Tageslimit des angemeldeten Jobsuchenden (eigener Wert, sonst LLM_TAGESLIMIT) */
        public int $tageslimit,
        /** Calls des angemeldeten Jobsuchenden heute (Kalendertag Europe/Berlin, alle Zwecke) */
        public int $eigeneCallsHeute,
        public array $zeilen,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->apiKey->istBereit();
    }

    public function tageslimitErreicht(): bool
    {
        return $this->eigeneCallsHeute >= $this->tageslimit;
    }
}
