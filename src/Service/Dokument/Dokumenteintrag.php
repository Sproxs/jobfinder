<?php

declare(strict_types=1);

namespace App\Service\Dokument;

use App\Entity\DokumentArt;

/**
 * Ein Dokument in der Liste, ohne Inhalt. Name und Dateiname sind null, wenn sie sich nicht entschlüsseln lassen.
 * `sichtungId` ist null bei einem allgemeinen Dokument, sonst der Treffer, an dem es hängt (#217).
 */
final readonly class Dokumenteintrag
{
    public function __construct(
        public int $id,
        public DokumentArt $art,
        public ?string $name,
        public ?string $dateiname,
        public string $mimeTyp,
        public int $groesse,
        public bool $standard,
        public \DateTimeImmutable $hochgeladenAm,
        public ?int $sichtungId = null,
    ) {
    }

    public function istEntschluesselbar(): bool
    {
        return null !== $this->name && null !== $this->dateiname;
    }
}
