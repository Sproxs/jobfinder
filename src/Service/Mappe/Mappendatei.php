<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Eine erstellte Bewerbungsmappe zum Herunterladen.
 */
final readonly class Mappendatei
{
    public function __construct(
        public string $dateiname,
        public string $mimeTyp,
        public string $inhalt,
    ) {
    }
}
