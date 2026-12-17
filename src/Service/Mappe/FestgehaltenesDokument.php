<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use App\Entity\DokumentArt;

/**
 * Ein Dokument in einer festgehaltenen Mappe. Der Name ist null, wenn er sich nicht entschlüsseln lässt; `geloescht`
 * sagt, ob das Dokument inzwischen gelöscht ist.
 */
final readonly class FestgehaltenesDokument
{
    public function __construct(
        public DokumentArt $art,
        public ?string $name,
        public string $pruefsumme,
        public bool $geloescht,
    ) {
    }
}
