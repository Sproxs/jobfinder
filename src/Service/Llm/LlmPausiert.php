<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Für diesen Jobsuchenden finden heute keine LLM-Calls mehr statt (Tageslimit erreicht oder Guthaben bei Anthropic
 * aufgebraucht); es fand kein weiterer Call statt. Am nächsten Kalendertag (00:00 Europe/Berlin) geht es weiter.
 * Kein Fehler: Treffer bleiben „noch nicht bewertet“ und werden nachgeholt.
 */
abstract class LlmPausiert extends \RuntimeException
{
}
