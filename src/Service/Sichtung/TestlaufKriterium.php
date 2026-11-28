<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Wie viele Stellen im Testlauf an einem Kriterium scheitern, mit einigen Beispielen.
 */
final readonly class TestlaufKriterium
{
    /**
     * @param int                  $anzahl    Stellen, die (auch) an diesem Kriterium scheitern
     * @param list<TestlaufStelle> $beispiele höchstens Testlauf::MAX_BEISPIELE, nach Stellen-ID
     */
    public function __construct(
        public Kriterium $kriterium,
        public int $anzahl,
        public array $beispiele,
    ) {
    }
}
