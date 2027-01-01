<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Sichtung;

/**
 * Eine frühere Bewerbung an dieselbe Firma in den letzten 90 Tagen (FirmaInNeunzigTagen), für die Rückfrage nach
 * „Bewerben“ (#344): welcher Treffer und wann.
 */
final readonly class FruehereBewerbung
{
    public function __construct(
        public Sichtung $sichtung,
        public \DateTimeImmutable $am,
    ) {
    }
}
