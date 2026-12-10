<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Ein Prompt aus `prompts/<name>.md` (CLAUDE.md): Text und Version. Jede inhaltliche Änderung erhöht die Version.
 */
final readonly class Prompt
{
    public function __construct(
        public string $name,
        public int $version,
        public string $text,
    ) {
    }
}
