<?php

declare(strict_types=1);

namespace App\Service\Ba;

final readonly class BaProbeErgebnis
{
    /**
     * @param list<array{datei: string, pfad: string, status: int, contentType: ?string}> $dateien
     * @param list<string>                                                                $warnungen
     */
    public function __construct(
        public array $dateien,
        public int $anzahlDetails,
        public int $anzahlVerguetungswerte,
        public array $warnungen,
    ) {
    }
}
