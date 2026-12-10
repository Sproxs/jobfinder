<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * LLM-Verbrauch für die Statusseite (Konzept § 4.6, § 4.7): Calls und Tokens heute und in den letzten
 * 30 Tagen je Zweck, mit Tageslimit und Modell. Alle Jobsuchenden zusammen, wie das Tageslimit.
 */
final readonly class LlmUebersicht
{
    /**
     * @param list<LlmZweckzeile> $zeilen nur Zwecke mit Calls in den letzten 30 Tagen, in der Reihenfolge von LlmZweck
     */
    public function __construct(
        /** ANTHROPIC_API_KEY gesetzt */
        public bool $eingerichtet,
        /** LLM_MODELL */
        public string $modell,
        /** LLM_TAGESLIMIT */
        public int $tageslimit,
        public array $zeilen,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }

    public function tageslimitErreicht(): bool
    {
        return $this->heute->calls >= $this->tageslimit;
    }
}
