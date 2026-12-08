<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Entity\BackupLauf;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Erstellt eine Sicherung der Datenbank (Konzept § 4.9): Dump in die Backup-Ablage, Protokoll
 * als BackupLauf, danach nur die letzten 4 Dumps behalten und, falls eingerichtet, die Dumps
 * verschlüsselt nach Google Drive spiegeln (dort bleiben ebenfalls die letzten 4).
 *
 * Ein Fehlschlag wirft nicht, sondern steht im BackupLauf (und auf der Statusseite);
 * eine halb geschriebene Datei wird entfernt, alte Dumps bleiben dann alle erhalten.
 * Ein fehlgeschlagener Upload löscht nichts, weder lokal noch in Drive.
 */
final readonly class Sicherung
{
    public const int BEHALTEN = 4;

    public function __construct(
        private Datenbankdump $dump,
        private BackupAblage $ablage,
        private DriveSpiegel $drive,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function erstellen(): BackupLauf
    {
        $gestartet = $this->uhr->now();
        $lauf = new BackupLauf($gestartet, BackupAblage::dateiname($gestartet));
        $datei = null;

        try {
            $datei = $this->ablage->neueDatei($gestartet);
            $this->dump->sichern($datei);
            clearstatcache(true, $datei);
            $groesse = filesize($datei);
            if (false === $groesse) {
                throw new DatenbankdumpFehlgeschlagen(\sprintf('Die Datei %s fehlt nach dem Dump.', basename($datei)));
            }
        } catch (\Throwable $e) {
            if (null !== $datei && is_file($datei)) {
                unlink($datei);
            }

            $lauf->fehlgeschlagenBeenden($this->uhr->now(), $e->getMessage());
            $this->speichern($lauf);
            $this->logger->error('Backup fehlgeschlagen: {fehler}', ['fehler' => $e->getMessage(), 'exception' => $e]);

            return $lauf;
        }

        $lauf->erfolgreichBeenden($this->uhr->now(), $groesse);
        $this->speichern($lauf);
        $this->logger->info('Backup {datei} erstellt ({groesse} Bytes)', ['datei' => $lauf->getDatei(), 'groesse' => $groesse]);

        foreach ($this->ablage->aufraeumen(self::BEHALTEN) as $geloescht) {
            $this->logger->info('Altes Backup {datei} gelöscht', ['datei' => $geloescht]);
        }

        $this->nachDriveSpiegeln($lauf);

        return $lauf;
    }

    private function nachDriveSpiegeln(BackupLauf $lauf): void
    {
        if (!$this->drive->istEingerichtet()) {
            return;
        }

        try {
            $this->drive->spiegeln(self::BEHALTEN);
        } catch (\Throwable $e) {
            $lauf->driveFehlgeschlagen($e->getMessage());
            $this->speichern($lauf);
            $this->logger->error('Upload nach Google Drive fehlgeschlagen: {fehler}', ['fehler' => $e->getMessage(), 'exception' => $e]);

            return;
        }

        $lauf->driveHochgeladen($this->uhr->now());
        $this->speichern($lauf);
        $this->logger->info('Backups nach Google Drive gespiegelt');
    }

    private function speichern(BackupLauf $lauf): void
    {
        $this->entityManager->persist($lauf);
        $this->entityManager->flush();
    }
}
