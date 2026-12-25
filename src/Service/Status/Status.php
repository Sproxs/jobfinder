<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\BackupLauf;
use App\Entity\QuellenLauf;

/**
 * Was die Statusseite dem Admin zeigt (Konzept § 4.7 Punkt 5, ADR 0007, E4).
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
        /** Mindestens ein BACKUP_DRIVE_*-Wert gesetzt */
        public bool $driveEingerichtet,
        /** Die zuletzt gestartete Sicherung mit einem Upload-Versuch nach Google Drive */
        public ?BackupLauf $letzterDriveVersuch,
        /** Zeitpunkt des letzten erfolgreichen Uploads nach Google Drive */
        public ?\DateTimeImmutable $letzterDriveUpload,
        /** Eingerichtet und der letzte Upload-Versuch ist fehlgeschlagen */
        public bool $driveWarnung,
        /** Laufender Image-Tag und Commit */
        public Laufversion $version,
        /** LLM_MODELL */
        public string $llmModell,
        /** LLM-Verbrauch aller Jobsuchenden heute und in den letzten 30 Tagen, als Summen je Zweck */
        public LlmVerbrauchstabelle $llmVerbrauch,
        /** Warteschlange, BA-Läufe, Umfang, Speicherplatz und die Ampel dazu (ADR 0007, E7) */
        public Auslastung $auslastung,
        /** Konten mit Tagesmail, heute verschickt, heute gescheitert, nur Zahlen (#269) */
        public Tagesmailversand $tagesmailversand,
        /** Calls und Tokens über die Keys von Admins (KI-Freigabe, ADR 0008) heute, Summe aller Jobsuchenden */
        public LlmSumme $llmUeberAdminsHeute = new LlmSumme(),
        /** dasselbe heute und an den 29 Kalendertagen davor */
        public LlmSumme $llmUeberAdminsDreissigTage = new LlmSumme(),
    ) {
    }
}
