<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Backup\BackupAblage;
use App\Service\Backup\DriveSpiegel;
use App\Service\Backup\DriveSpiegelFehlgeschlagen;

/**
 * Google Drive ohne Netz und ohne rclone: merkt sich bei jedem Spiegeln, welche Backups gerade in der
 * Ablage liegen, oder scheitert. Die Backups „in Drive“ und das Holen sind frei vorgebbar.
 */
final class DriveSpiegelAttrappe implements DriveSpiegel
{
    /** @var list<array{behalten: int, ablage: list<string>}> */
    public array $gespiegelt = [];

    /** @var list<string> */
    public array $geholt = [];

    /**
     * @param list<string> $backupsInDrive
     */
    public function __construct(
        public bool $eingerichtet = true,
        public ?string $fehler = null,
        private readonly ?BackupAblage $ablage = null,
        public array $backupsInDrive = [],
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->eingerichtet;
    }

    public function spiegeln(int $behalten): void
    {
        $this->gespiegelt[] = ['behalten' => $behalten, 'ablage' => $this->ablage?->backups() ?? []];

        if (null !== $this->fehler) {
            throw new DriveSpiegelFehlgeschlagen($this->fehler);
        }
    }

    public function backups(): array
    {
        if (null !== $this->fehler) {
            throw new DriveSpiegelFehlgeschlagen($this->fehler);
        }

        return $this->backupsInDrive;
    }

    public function holen(string $datei): string
    {
        $this->geholt[] = $datei;

        if (null !== $this->fehler) {
            throw new DriveSpiegelFehlgeschlagen($this->fehler);
        }
        if (null === $this->ablage || !\in_array($datei, $this->backupsInDrive, true)) {
            throw new DriveSpiegelFehlgeschlagen(\sprintf('Backup %s nicht in Google Drive gefunden.', $datei));
        }

        $pfad = $this->ablage->verzeichnisAnlegen().'/'.$datei;
        file_put_contents($pfad, 'aus drive');

        return $pfad;
    }
}
