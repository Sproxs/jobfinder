<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Service\Mappe\FestgehaltenesDokument;

/**
 * Eine verschickte Mail einer automatischen Bewerbung (#303, VerschickteMail), entschlüsselt zur Anzeige: Empfänger (im Probelauf: an wen sie gegangen wäre),
 * Zeitpunkt, Text und Dokumente. Ein Wert ist null, wenn er sich nicht entschlüsseln lässt.
 */
final readonly class VerschickteBewerbung
{
    /**
     * @param list<FestgehaltenesDokument> $dokumente
     */
    public function __construct(
        public bool $probelauf,
        public \DateTimeImmutable $am,
        public ?string $empfaenger,
        public bool $istFreemail,
        public ?string $text,
        public array $dokumente,
    ) {
    }
}
