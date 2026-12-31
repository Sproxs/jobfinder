<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Ergebnis eines Starts der geplanten Aufgabe (#322).
 */
final readonly class AboStartantwort
{
    /**
     * @param int|null                $status   HTTP-Status; null ohne Antwort (keine Verbindung)
     * @param \DateTimeImmutable|null $wiederAb nur bei Gedrosselt: frühester nächster Start laut Retry-After
     */
    public function __construct(
        public AboStartergebnis $ergebnis,
        public ?int $status = null,
        public ?\DateTimeImmutable $wiederAb = null,
    ) {
    }
}
