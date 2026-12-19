<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

/**
 * Der Feed von Arbeitnow (`GET /api/job-board-api`, docs/quellen.md): eine Seite nach der anderen, neueste zuerst,
 * ohne Filter.
 */
interface ArbeitnowFeed
{
    /**
     * Die Anzeigen einer Seite (ab 1), wie Arbeitnow sie liefert; eine leere Liste nach der letzten Seite.
     *
     * @return list<array<mixed>>
     *
     * @throws ArbeitnowFeedFehler bei Netzfehler, HTTP-Fehlerstatus oder unerwarteter Antwort
     */
    public function seite(int $nummer): array;
}
