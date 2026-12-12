<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * LLM-Verbrauch heute und in den letzten 30 Tagen je Zweck (Konzept § 4.6): auf der Statusseite die Summen aller
 * Jobsuchenden, in den Einstellungen nur der eigene (ADR 0007, E4).
 */
final readonly class LlmVerbrauchstabelle
{
    /**
     * @param list<LlmZweckzeile> $zeilen nur Zwecke mit Calls in den letzten 30 Tagen, in der Reihenfolge von LlmZweck
     */
    public function __construct(
        public array $zeilen,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }
}
