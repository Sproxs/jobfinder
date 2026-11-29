<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

/**
 * Eine Seite der Trefferliste.
 */
final readonly class Trefferseite
{
    /**
     * @param list<Trefferzeile> $treffer
     * @param int                $gesamt  Treffer über alle Seiten
     * @param int                $seite   ab 1
     * @param int                $seiten  mindestens 1
     */
    public function __construct(
        public array $treffer,
        public int $gesamt,
        public int $seite,
        public int $seiten,
    ) {
    }
}
