<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use App\Entity\MappeFormat;

/**
 * Ein festgehaltener Download der Bewerbungsmappe zur Anzeige, mit entschlüsselten Namen.
 */
final readonly class FestgehalteneMappe
{
    /**
     * @param list<FestgehaltenesDokument> $dokumente in Mappen-Reihenfolge
     */
    public function __construct(
        public \DateTimeImmutable $heruntergeladenAm,
        public MappeFormat $format,
        public array $dokumente,
    ) {
    }
}
