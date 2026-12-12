<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\LlmZweck;

/**
 * Verbrauch eines Zwecks mit einem Modell heute und in den letzten 30 Tagen.
 */
final readonly class LlmZweckzeile
{
    public function __construct(
        public LlmZweck $zweck,
        /** Modell, mit dem die Calls stattfanden (LlmVerbrauch.modell) */
        public string $modell,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }
}
