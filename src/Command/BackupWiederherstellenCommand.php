<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Backup\BackupAblage;
use App\Service\Backup\Dateigroesse;
use App\Service\Backup\Datenbankdump;
use App\Service\Backup\DatenbankdumpFehlgeschlagen;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:backup:wiederherstellen', description: 'Ersetzt die Datenbank durch den Stand aus einem Backup (ohne Datei: listet die Backups)')]
final class BackupWiederherstellenCommand extends Command
{
    public function __construct(
        private readonly Datenbankdump $dump,
        private readonly BackupAblage $ablage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('datei', InputArgument::OPTIONAL, 'Name eines Backups im Backup-Verzeichnis (z. B. jobfinder-2026-11-29-030000.dump) oder Pfad zu einer Dump-Datei')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ohne Rückfrage wiederherstellen')
            ->setHelp(<<<'HILFE'
                Ersetzt den <info>gesamten</info> Inhalt der Datenbank durch den Stand aus dem Backup.
                Tabellen, die nicht im Backup stehen (etwa aus neueren Migrationen), werden entfernt.
                Vorher Worker und Scheduler stoppen (<info>docker compose stop worker scheduler</info>),
                danach <info>doctrine:migrations:migrate</info> ausführen und beide wieder starten (siehe README).
                HILFE)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $datei = $input->getArgument('datei');

        if (null === $datei) {
            $this->backupsAuflisten($io);

            return Command::SUCCESS;
        }
        \assert(\is_string($datei));

        $pfad = $this->ablage->pfad($datei);
        if (null === $pfad) {
            $io->error(\sprintf('Backup „%s“ nicht gefunden.', $datei));
            $this->backupsAuflisten($io);

            return Command::FAILURE;
        }

        if (!$input->getOption('force')) {
            $io->warning(\sprintf('Die Datenbank wird vollständig durch den Stand aus %s ersetzt. Alles, was seitdem dazukam, geht verloren, auch Tabellen, die nicht im Backup stehen. Worker und Scheduler sollten gestoppt sein.', $pfad));
            if (!$io->askQuestion(new ConfirmationQuestion('Wirklich wiederherstellen? (ja/nein)', false, '/^(j|y)/i'))) {
                $io->text('Abgebrochen, nichts geändert.');

                return Command::FAILURE;
            }
        }

        try {
            $this->dump->wiederherstellen($pfad);
        } catch (DatenbankdumpFehlgeschlagen $e) {
            $io->error('Wiederherstellen fehlgeschlagen, die Datenbank ist unverändert: '.$e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Datenbank aus %s wiederhergestellt. Jetzt doctrine:migrations:migrate ausführen und Worker und Scheduler wieder starten.', basename($pfad)));

        return Command::SUCCESS;
    }

    private function backupsAuflisten(SymfonyStyle $io): void
    {
        $backups = $this->ablage->backups();
        if ([] === $backups) {
            $io->text(\sprintf('Keine Backups in %s.', $this->ablage->verzeichnis()));

            return;
        }

        $io->text(\sprintf('Backups in %s, neueste zuerst:', $this->ablage->verzeichnis()));
        $io->table(['Datei', 'Größe'], array_map(
            fn (string $backup): array => [$backup, Dateigroesse::lesbar((int) filesize($this->ablage->verzeichnis().'/'.$backup))],
            $backups,
        ));
    }
}
