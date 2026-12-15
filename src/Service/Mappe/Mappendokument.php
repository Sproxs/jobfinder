<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use App\Service\Dokument\Dokumenteintrag;

/**
 * Ein Dokument in der Auswahl einer Bewerbungsmappe, mit der Vorauswahl.
 */
final readonly class Mappendokument
{
    public function __construct(
        public Dokumenteintrag $dokument,
        public bool $vorausgewaehlt,
    ) {
    }
}
