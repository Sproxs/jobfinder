<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\BackupLauf;
use App\Entity\Jobsuchender;
use App\Message\Heartbeat;
use App\Repository\BackupLaufRepository;
use App\Repository\EinstellungRepository;
use App\Repository\QuellenLaufRepository;
use App\Scheduler\Wochentermin;
use App\Service\Backup\DriveSpiegel;
use App\Service\Heartbeat\HeartbeatPing;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Sammelt die Daten für die Statusseite (Konzept § 4.7 Punkt 5).
 */
final readonly class Statusabfrage
{
    public const int ANZAHL_QUELLENLAEUFE = 50;

    /** Drei verpasste Heartbeats (alle 5 Minuten) */
    public const int HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN = 15;

    /** Wöchentliches Backup plus ein Tag Luft */
    public const int BACKUP_UEBERFAELLIG_NACH_TAGEN = 8;

    public function __construct(
        private QuellenLaufRepository $quellenlaeufe,
        private BackupLaufRepository $backuplaeufe,
        private EinstellungRepository $einstellungen,
        #[Autowire(service: 'messenger.transport.failed')]
        private MessageCountAwareInterface $failureTransport,
        private HeartbeatPing $heartbeatPing,
        private DriveSpiegel $drive,
        private ClockInterface $uhr,
        private Laufversion $version,
        private LlmVerbrauchsabfrage $llmVerbrauch,
        #[Autowire(env: 'BACKUP_ZEITPLAN')]
        private string $backupZeitplan,
    ) {
    }

    /**
     * @param Jobsuchender $angemeldet für API-Key und Tageslimit im Abschnitt LLM
     */
    public function abfragen(Jobsuchender $angemeldet): Status
    {
        $letzterHeartbeat = $this->letzterHeartbeat();
        $letztesBackup = $this->backuplaeufe->letzter();
        $driveEingerichtet = $this->drive->istEingerichtet();
        $letzterDriveVersuch = $driveEingerichtet ? $this->backuplaeufe->letzterDriveVersuch() : null;

        return new Status(
            $this->quellenlaeufe->letzte(self::ANZAHL_QUELLENLAEUFE),
            $this->failureTransport->getMessageCount(),
            $letzterHeartbeat,
            null === $letzterHeartbeat
                || $letzterHeartbeat < $this->uhr->now()->modify(\sprintf('-%d minutes', self::HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN)),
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
            $this->llmVerbrauch->abfragen($angemeldet),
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

    private function letzterHeartbeat(): ?\DateTimeImmutable
    {
        $wert = $this->einstellungen->wert(Heartbeat::EINSTELLUNG);
        if (null === $wert) {
            return null;
        }

        $zeitpunkt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $wert);

        return false === $zeitpunkt ? null : $zeitpunkt;
    }
}
