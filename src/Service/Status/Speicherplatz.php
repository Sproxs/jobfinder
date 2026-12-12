<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Freier Speicherplatz für die Auslastung (Konzept § 4.7).
 */
interface Speicherplatz
{
    /**
     * Freie Bytes auf dem Dateisystem des Volumes mit den Backups; null, wenn es sich nicht messen lässt.
     */
    public function freiAufBackupVolume(): ?int;
}
