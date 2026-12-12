<?php

declare(strict_types=1);

namespace App\Service\Status;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Misst den freien Speicherplatz des Dateisystems, auf dem BACKUP_VERZEICHNIS liegt (in den Containern das Volume
 * `backups` unter `/backups`).
 */
final readonly class DateisystemSpeicherplatz implements Speicherplatz
{
    public function __construct(
        #[Autowire(env: 'resolve:BACKUP_VERZEICHNIS')]
        private string $backupVerzeichnis,
    ) {
    }

    public function freiAufBackupVolume(): ?int
    {
        if (!is_dir($this->backupVerzeichnis)) {
            return null;
        }

        $frei = disk_free_space($this->backupVerzeichnis);

        return false === $frei ? null : (int) $frei;
    }
}
