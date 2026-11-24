<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Ba\BaProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:ba:probe',
    description: 'Ruft Suchen (v4 und v6) und Details bei der BA ab und legt die Antworten anonymisiert als Testdaten ab',
)]
final class BaProbeCommand extends Command
{
    public function __construct(
        private readonly BaProbe $probe,
        #[Autowire('%kernel.project_dir%/tests/Fixtures/ba')]
        private readonly string $standardZiel,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('ziel', null, InputOption::VALUE_REQUIRED, 'Zielverzeichnis', $this->standardZiel);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ziel = $input->getOption('ziel');
        \assert(\is_string($ziel));

        $io->text(\sprintf('Rufe die BA-Jobsuche ab (1 Anfrage pro Sekunde), Ziel: %s', $ziel));
        $ergebnis = $this->probe->ausfuehren($ziel);

        $io->table(
            ['Datei', 'Status', 'Pfad'],
            array_map(static fn (array $datei): array => [$datei['datei'], $datei['status'], $datei['pfad']], $ergebnis->dateien),
        );
        $io->text(\sprintf('%d Detail-Abrufe, %d verschiedene Vergütungsangaben (verguetung.json).', $ergebnis->anzahlDetails, $ergebnis->anzahlVerguetungswerte));
        $io->note('Vor dem Commit durchsehen: Namen von Ansprechpartnern erkennt die Anonymisierung nur nach „Frau“/„Herr“ und „Ansprechpartner“.');

        if ([] !== $ergebnis->warnungen) {
            $io->warning($ergebnis->warnungen);

            return Command::FAILURE;
        }

        $io->success('Testdaten abgelegt.');

        return Command::SUCCESS;
    }
}
