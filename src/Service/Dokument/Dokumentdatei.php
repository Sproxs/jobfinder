<?php

declare(strict_types=1);

namespace App\Service\Dokument;

/**
 * Ein entschlüsseltes Dokument zum Herunterladen.
 */
final readonly class Dokumentdatei
{
    public function __construct(
        public string $dateiname,
        public string $mimeTyp,
        public string $inhalt,
    ) {
    }
}
