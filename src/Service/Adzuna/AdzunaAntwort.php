<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

/**
 * Rohe Antwort der Suche von Adzuna.
 */
final readonly class AdzunaAntwort
{
    public function __construct(
        public int $status,
        public string $inhalt,
    ) {
    }

    /**
     * Adzuna lehnt die Zugangsdaten ab (falscher Key, gesperrt, Kontingent aufgebraucht).
     */
    public function istZugangAbgelehnt(): bool
    {
        return 401 === $this->status || 403 === $this->status;
    }
}
