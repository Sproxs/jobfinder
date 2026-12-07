<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\BackupLauf;
use App\Entity\QuellenLauf;

/**
 * Was die Statusseite zeigt.
 */
final readonly class Status
{
    /**
     * @param list<QuellenLauf> $quellenlaeufe neueste zuerst
     */
    public function __construct(
        public array $quellenlaeufe,
        public int $fehlgeschlageneMessages,
        public ?\DateTimeImmutable $letzterHeartbeat,
        public bool $heartbeatUeberfaellig,
        /** HEARTBEAT_PING_URL gesetzt: Der Heartbeat pingt healthchecks.io */
        public bool $heartbeatPingEingerichtet,
        /** Die zuletzt gestartete Sicherung, erfolgreich oder nicht */
        public ?BackupLauf $letztesBackup,
        public ?BackupLauf $letztesErfolgreichesBackup,
        /** Letzte Sicherung fehlgeschlagen oder älter als 8 Tage */
        public bool $backupWarnung,
        /** Nächster Termin laut BACKUP_ZEITPLAN */
        public \DateTimeImmutable $naechstesBackup,
    ) {
    }
}
