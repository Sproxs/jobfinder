<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\BackupLauf;
use App\Repository\BackupLaufRepository;
use App\Repository\QuellenLaufRepository;
use App\Scheduler\Wochentermin;
use App\Service\Backup\DriveSpiegel;
use App\Service\Heartbeat\HeartbeatPing;
use App\Service\Heartbeat\LetzterHeartbeat;
use App\Service\Llm\Llm;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Sammelt die Daten für die Statusseite (Konzept § 4.7 Punkt 5). Sie gehört dem Admin und zeigt nichts zum Konto
 * des Angemeldeten; das steht in den Einstellungen (Kontouebersicht, ADR 0007, E4).
 */
final readonly class Statusabfrage
{
    public const int ANZAHL_QUELLENLAEUFE = 50;

    public const int HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN = LetzterHeartbeat::UEBERFAELLIG_NACH_MINUTEN;

    /** Wöchentliches Backup plus ein Tag Luft */
    public const int BACKUP_UEBERFAELLIG_NACH_TAGEN = 8;

    public function __construct(
        private QuellenLaufRepository $quellenlaeufe,
        private BackupLaufRepository $backuplaeufe,
        private LetzterHeartbeat $heartbeat,
        #[Autowire(service: 'messenger.transport.failed')]
        private MessageCountAwareInterface $failureTransport,
        private HeartbeatPing $heartbeatPing,
        private DriveSpiegel $drive,
        private ClockInterface $uhr,
        private Laufversion $version,
        private LlmVerbrauchsabfrage $llmVerbrauch,
        private Llm $llm,
        private Auslastungsabfrage $auslastung,
        private Tagesmailversandabfrage $tagesmailversand,
        #[Autowire(env: 'BACKUP_ZEITPLAN')]
        private string $backupZeitplan,
    ) {
    }

    public function abfragen(): Status
    {
        $letzterHeartbeat = $this->heartbeat->zeitpunkt();
        $heartbeatUeberfaellig = $this->heartbeat->istUeberfaellig();
        $letztesBackup = $this->backuplaeufe->letzter();
        $driveEingerichtet = $this->drive->istEingerichtet();
        $letzterDriveVersuch = $driveEingerichtet ? $this->backuplaeufe->letzterDriveVersuch() : null;

        return new Status(
            $this->quellenlaeufe->letzte(self::ANZAHL_QUELLENLAEUFE),
            $this->failureTransport->getMessageCount(),
            $letzterHeartbeat,
            $heartbeatUeberfaellig,
            $this->heartbeatPing->istEingerichtet(),
            $letztesBackup,
            null === $letztesBackup || $letztesBackup->istErfolgreich() ? $letztesBackup : $this->backuplaeufe->letzterErfolgreicher(),
            null !== $letztesBackup && $this->backupWarnung($letztesBackup),
            (new Wochentermin($this->backupZeitplan))->getNextRunDate($this->uhr->now()),
            $driveEingerichtet,
            $letzterDriveVersuch,
            $driveEingerichtet ? $this->backuplaeufe->letzterDriveUpload()?->getDriveHochgeladen() : null,
            null !== $letzterDriveVersuch?->getDriveFehler(),
            $this->version,
            $this->llm->modell(),
            $this->llmVerbrauch->allerJobsuchenden(),
            $this->auslastung->abfragen($heartbeatUeberfaellig),
            $this->tagesmailversand->abfragen(),
            ...$this->llmVerbrauch->ueberAdmins(),
        );
    }

    /**
     * Ohne jedes Backup gibt es keine Warnung: Vor dem ersten Termin ist nichts versäumt.
     */
    private function backupWarnung(BackupLauf $letztes): bool
    {
        $zeitpunkt = $letztes->getBeendet() ?? $letztes->getGestartet();

        return !$letztes->istErfolgreich()
            || $zeitpunkt < $this->uhr->now()->modify(\sprintf('-%d days', self::BACKUP_UEBERFAELLIG_NACH_TAGEN));
    }
}
