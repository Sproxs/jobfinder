<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;

/**
 * Ein LLM-Call (Konzept § 4.6): Systemprompt, Eingabe und das JSON-Schema, nach dem die Antwort kommen muss
 * (strukturierte Ausgabe, ADR 0005). Zweck und Jobsuchender stehen danach im LlmVerbrauch.
 */
final readonly class LlmAnfrage
{
    public const int STANDARD_MAX_TOKENS = 2048;

    /**
     * @param array<string, mixed> $schema       JSON-Schema der Antwort (ein Objekt)
     * @param Jobsuchender         $jobsuchender für wen der Call ist
     * @param int                  $maxTokens    Obergrenze für die Antwort; wird sie erreicht, ist die Antwort abgeschnitten
     * @param string|null          $modell       Modell für diesen Call; null = das eingestellte (LLM_MODELL)
     */
    public function __construct(
        public string $systemprompt,
        public string $eingabe,
        public array $schema,
        public LlmZweck $zweck,
        public Jobsuchender $jobsuchender,
        public int $maxTokens = self::STANDARD_MAX_TOKENS,
        public ?string $modell = null,
    ) {
    }
}
