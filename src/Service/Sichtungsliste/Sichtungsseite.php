<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

/**
 * Eine Seite der Sichtungen.
 */
final readonly class Sichtungsseite
{
    /**
     * @param list<Sichtungszeile> $sichtungen
     * @param int                  $gesamt     gescheiterte Sichtungen über alle Seiten
     * @param int                  $seite      ab 1
     * @param int                  $seiten     mindestens 1
     */
    public function __construct(
        public array $sichtungen,
        public int $gesamt,
        public int $seite,
        public int $seiten,
    ) {
    }
}
