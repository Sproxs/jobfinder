<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\LlmZweck;

/**
 * Verbrauch eines Zwecks heute und in den letzten 30 Tagen.
 */
final readonly class LlmZweckzeile
{
    public function __construct(
        public LlmZweck $zweck,
        public LlmSumme $heute,
        public LlmSumme $dreissigTage,
    ) {
    }
}
