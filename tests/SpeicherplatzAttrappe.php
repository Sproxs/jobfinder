<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Status\Speicherplatz;

/**
 * Freier Speicherplatz mit festem Wert, unabhängig vom Rechner, auf dem die Tests laufen.
 */
final readonly class SpeicherplatzAttrappe implements Speicherplatz
{
    public function __construct(private ?int $frei = 50 * 1024 * 1024 * 1024)
    {
    }

    public function freiAufBackupVolume(): ?int
    {
        return $this->frei;
    }
}
