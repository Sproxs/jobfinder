<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Das Guthaben im Anthropic-Konto des Jobsuchenden ist aufgebraucht (ADR 0006, K5). Wie beim Tageslimit gehen für
 * ihn bis zum nächsten Kalendertag (Europe/Berlin) keine Calls mehr raus; dann wird es wieder versucht.
 */
final class GuthabenAufgebraucht extends LlmPausiert
{
    public function __construct()
    {
        parent::__construct('Guthaben im Anthropic-Konto aufgebraucht; es wird morgen wieder versucht.');
    }
}
