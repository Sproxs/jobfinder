<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Backup\Dateigroesse;
use App\Service\Backup\DriveSpiegel;
use App\Service\Backup\DriveSpiegelFehlgeschlagen;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:backup:aus-drive', description: 'Holt ein Backup entschlüsselt aus Google Drive ins Backup-Verzeichnis (ohne Datei: listet die Backups in Drive)')]
final class BackupAusDriveCommand extends Command
{
    public function __construct(
        private readonly DriveSpiegel $drive,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('datei', InputArgument::OPTIONAL, 'Name eines Backups in Google Drive, z. B. jobfinder-2026-11-29-030000.dump')
            ->setHelp(<<<'HILFE'
                Lädt das Backup aus Google Drive, entschlüsselt es und legt es ins Backup-Verzeichnis.
                Eine Datei mit demselben Namen dort wird überschrieben. Die Datenbank bleibt unverändert;
                einspielen danach mit <info>app:backup:wiederherstellen</info> (siehe README).
                HILFE)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->drive->istEingerichtet()) {
            $io->error('Google Drive ist nicht eingerichtet (BACKUP_DRIVE_* in .env.local, siehe README).');

            return Command::FAILURE;
        }

        $datei = $input->getArgument('datei');

        try {
            if (null === $datei) {
                $this->backupsAuflisten($io);

                return Command::SUCCESS;
            }
            \assert(\is_string($datei));

            $pfad = $this->drive->holen($datei);
        } catch (DriveSpiegelFehlgeschlagen $e) {
            $io->error('Google Drive: '.$e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('%s aus Google Drive geholt (%s): %s. Einspielen mit app:backup:wiederherstellen %s', basename($pfad), Dateigroesse::lesbar((int) filesize($pfad)), $pfad, basename($pfad)));

        return Command::SUCCESS;
    }

    private function backupsAuflisten(SymfonyStyle $io): void
    {
        $backups = $this->drive->backups();
        if ([] === $backups) {
            $io->text('Keine Backups in Google Drive.');

            return;
        }

        $io->text('Backups in Google Drive, neueste zuerst:');
        $io->listing($backups);
    }
}
