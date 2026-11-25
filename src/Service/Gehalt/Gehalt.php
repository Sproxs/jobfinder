<?php

declare(strict_types=1);

namespace App\Service\Gehalt;

/**
 * Ein von der Quelle eindeutig angegebenes Gehalt: Jahresbrutto Vollzeit in ganzen Euro.
 * Ein Festgehalt hat min = max. Unbekannt ist kein Gehalt, sondern null.
 */
final readonly class Gehalt
{
    /**
     * @param bool $hochgerechnet aufs Jahr hochgerechnet (z. B. aus einem Stundenlohn)
     */
    public function __construct(
        public int $min,
        public int $max,
        public bool $hochgerechnet = false,
    ) {
        if ($min <= 0 || $min > $max) {
            throw new \InvalidArgumentException(\sprintf('Gehalt: ungültige Spanne %d bis %d.', $min, $max));
        }
    }

    /**
     * Der Wert, der beim Sichten gegen das Mindestgehalt zählt: bei einer Spanne der obere (Konzept § 4.5).
     */
    public function wertFuerMindestgehalt(): int
    {
        return $this->max;
    }
}
