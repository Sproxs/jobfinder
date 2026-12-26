<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Für diesen Jobsuchenden finden gerade keine LLM-Calls statt; es fand kein weiterer Call statt. Beim Tageslimit geht
 * es am nächsten Kalendertag (00:00 Europe/Berlin) weiter, bei aufgebrauchtem Guthaben nach einer Stunde
 * (GuthabenAufgebraucht::$bis, #285). Kein Fehler: Treffer bleiben „noch nicht bewertet“ und werden nachgeholt.
 */
abstract class LlmPausiert extends \RuntimeException
{
}
