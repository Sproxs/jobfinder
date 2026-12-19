<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

/**
 * Was der Messbefehl von einer Anzeige bei Adzuna braucht.
 */
final readonly class AdzunaAnzeige
{
    public function __construct(
        public string $id,
        public string $firma,
        public string $titel,
        /** `salary_is_predicted = 1`: Adzuna hat das Gehalt geschätzt, laut Glossar ist das kein Gehalt */
        public bool $gehaltGeschaetzt,
    ) {
    }
}
