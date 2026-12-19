<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Arbeitnow\ArbeitnowFeed;
use App\Service\Arbeitnow\ArbeitnowFeedFehler;

/**
 * Arbeitnow-Feed ohne Netz: liefert die vorgegebenen Seiten (ab 1), danach leere Seiten. Eine Seite, die ein
 * ArbeitnowFeedFehler ist, wird geworfen. Merkt sich die abgerufenen Seiten.
 */
final class ArbeitnowFeedAttrappe implements ArbeitnowFeed
{
    /** @var list<int> */
    public array $abgerufen = [];

    /**
     * @param list<list<array<mixed>>|ArbeitnowFeedFehler> $seiten
     */
    public function __construct(private readonly array $seiten)
    {
    }

    public function seite(int $nummer): array
    {
        $this->abgerufen[] = $nummer;
        $seite = $this->seiten[$nummer - 1] ?? [];
        if ($seite instanceof ArbeitnowFeedFehler) {
            throw $seite;
        }

        return $seite;
    }
}
