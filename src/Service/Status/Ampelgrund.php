<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Ein Grund, warum die Ampel der Auslastung nicht grün ist.
 */
final readonly class Ampelgrund
{
    public function __construct(
        public Ampel $ampel,
        public string $text,
    ) {
    }
}
