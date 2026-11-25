<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Rohe Antwort der BA-Jobsuche.
 */
final readonly class BaAntwort
{
    /**
     * @param string $pfad Pfad mit Query relativ zu `…/jobsuche-service/pc/`, z. B. `v6/jobs?was=PHP`
     */
    public function __construct(
        public string $pfad,
        public int $status,
        public ?string $contentType,
        public string $inhalt,
    ) {
    }

    public function istJson(): bool
    {
        return null !== $this->contentType && str_contains(strtolower($this->contentType), 'json');
    }
}
