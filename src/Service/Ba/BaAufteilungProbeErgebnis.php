<?php

declare(strict_types=1);

namespace App\Service\Ba;

final readonly class BaAufteilungProbeErgebnis
{
    /**
     * @param array<string, array{int, int, bool}> $facetten  pro Facette: Summe ihrer Zählungen, Summe der Teilabfragen, ob sie genau teilt
     * @param list<string>                         $warnungen
     */
    public function __construct(
        public ?int $maxErgebnisse,
        public array $facetten,
        public array $warnungen,
    ) {
    }
}
