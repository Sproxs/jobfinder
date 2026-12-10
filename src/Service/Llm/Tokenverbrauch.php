<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Was ein Call beim Anbieter verbraucht hat, laut dessen Antwort.
 */
final readonly class Tokenverbrauch
{
    public function __construct(
        /** Modell laut Antwort des Anbieters */
        public string $modell,
        public int $inputTokens,
        public int $outputTokens,
    ) {
    }
}
