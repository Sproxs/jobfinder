<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wie viele Seiten der Firma ein Lauf noch abrufen darf (Konzept § 4.12, #304): Der Lauf des automatischen Bewerbens
 * teilt sich ein Kontingent zwischen den Abrufen vor dem Anstoßen (Bewerbungsauswahl) und denen für die übrigen
 * passenden Treffer (Originalanzeigenlauf). Zählt auch Abrufe, die vor einer Ausnahme geschahen.
 */
final class Abrufkontingent
{
    private int $rest;

    public function __construct(int $hoechstens)
    {
        if ($hoechstens < 0) {
            throw new \InvalidArgumentException('Das Kontingent darf nicht negativ sein.');
        }
        $this->rest = $hoechstens;
    }

    public function istErschoepft(): bool
    {
        return $this->rest <= 0;
    }

    public function verbrauchen(): void
    {
        if ($this->rest > 0) {
            --$this->rest;
        }
    }

    public function rest(): int
    {
        return $this->rest;
    }
}
