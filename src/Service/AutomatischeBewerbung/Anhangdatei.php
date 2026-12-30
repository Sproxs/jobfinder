<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Eine PDF im Anhang einer Bewerbung (#303).
 */
final readonly class Anhangdatei
{
    public function __construct(
        public string $dateiname,
        public string $inhalt,
    ) {
    }
}
