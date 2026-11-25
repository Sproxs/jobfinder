<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Backup\Dateigroesse;
use App\Service\Backup\Sicherung;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:backup', description: 'Sichert die Datenbank sofort (wie das wöchentliche Backup, die letzten 4 bleiben)')]
final class BackupCommand extends Command
{
    public function __construct(
        private readonly Sicherung $sicherung,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $lauf = $this->sicherung->erstellen();

        if (!$lauf->istErfolgreich()) {
            $io->error('Backup fehlgeschlagen: '.$lauf->getFehler());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Backup %s erstellt (%s).', $lauf->getDatei(), Dateigroesse::lesbar($lauf->getGroesse() ?? 0)));

        return Command::SUCCESS;
    }
}
