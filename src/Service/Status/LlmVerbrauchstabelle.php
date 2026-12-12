<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * LLM-Verbrauch heute und in den letzten 30 Tagen je Zweck und Modell (Konzept § 4.6): auf der Statusseite die Summen aller
 * Jobsuchenden, in den Einstellungen nur der eigene (ADR 0007, E4).
 */
final readonly class LlmVerbrauchstabelle
{
    /**
     * @param list<LlmZweckzeile> $zeilen je Zweck und Modell mit Calls in den letzten 30 Tagen eine Zeile, in der Reihenfolge von
     *                                    LlmZweck, darin nach Modell
     */
    public function __construct(
        public array $zeilen,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }
}
