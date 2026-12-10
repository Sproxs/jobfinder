<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Was die Einstellungen über den API-Key eines Jobsuchenden zeigen (ADR 0006, K8): nie den Key, nur ob einer
 * hinterlegt ist, seit wann, seine letzten 4 Zeichen und ob Anthropic ihn als ungültig gemeldet hat.
 */
final readonly class ApiKeyStand
{
    public function __construct(
        public bool $hinterlegt,
        public ?\DateTimeImmutable $hinterlegtAm = null,
        /** null, wenn kein Key hinterlegt ist oder er sich nicht entschlüsseln lässt */
        public ?string $letzteVierZeichen = null,
        public ?\DateTimeImmutable $ungueltigSeit = null,
    ) {
    }

    /**
     * Ein Key ist hinterlegt, lässt sich aber nicht entschlüsseln (Q6): Er gilt als „neu eingeben“, nicht als Fehler.
     */
    public function mussNeuEingegebenWerden(): bool
    {
        return $this->hinterlegt && null === $this->letzteVierZeichen;
    }
}
