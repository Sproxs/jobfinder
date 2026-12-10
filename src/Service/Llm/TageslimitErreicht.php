<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Das Tageslimit des Jobsuchenden für LLM-Calls (eigener Wert aus den Einstellungen, sonst LLM_TAGESLIMIT, Konzept
 * § 4.6) ist erreicht; es fand kein Call statt. Am nächsten Kalendertag (Europe/Berlin) geht es weiter.
 */
final class TageslimitErreicht extends LlmPausiert
{
    public function __construct(public readonly int $tageslimit)
    {
        parent::__construct(\sprintf('Tageslimit für LLM-Calls erreicht (%d pro Tag); es geht morgen weiter.', $tageslimit));
    }
}
