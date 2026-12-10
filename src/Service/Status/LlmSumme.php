<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Calls und Tokens in einem Zeitraum.
 */
final readonly class LlmSumme
{
    public function __construct(
        public int $calls = 0,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
    ) {
    }

    public function plus(self $andere): self
    {
        return new self($this->calls + $andere->calls, $this->inputTokens + $andere->inputTokens, $this->outputTokens + $andere->outputTokens);
    }
}
