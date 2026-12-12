<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Ergebnis der Einstufung: die schlechteste Stufe und alle Gründe, die nicht grün sind.
 */
final readonly class Ampelstand
{
    /**
     * @param list<Ampelgrund> $gruende leer bei Grün
     */
    public function __construct(
        public Ampel $ampel,
        public array $gruende,
    ) {
    }
}
