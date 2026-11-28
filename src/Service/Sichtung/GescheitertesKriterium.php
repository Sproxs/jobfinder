<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Ein Filtergrund mit dem Kriterium, zu dem er gehört.
 */
final readonly class GescheitertesKriterium
{
    public function __construct(
        public Kriterium $kriterium,
        public string $grund,
    ) {
    }
}
