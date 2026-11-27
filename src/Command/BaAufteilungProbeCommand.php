<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Ba\BaAufteilungProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:ba:probe-aufteilung',
    description: 'Prüft live, ob sich eine BA-Abfrage über 10.000 Treffer nach Facetten aufteilen lässt, und legt die Antworten als Testdaten ab',
)]
final class BaAufteilungProbeCommand extends Command
{
    public function __construct(
        private readonly BaAufteilungProbe $probe,
        #[Autowire('%kernel.project_dir%/tests/Fixtures/ba/aufteilung')]
        private readonly string $standardZiel,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('was', null, InputOption::VALUE_REQUIRED, 'Keyword einer deutschlandweiten Abfrage mit mehr als 10.000 Treffern', 'Mitarbeiter')
            ->addOption('ziel', null, InputOption::VALUE_REQUIRED, 'Zielverzeichnis', $this->standardZiel);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $was = $input->getOption('was');
        $ziel = $input->getOption('ziel');
        \assert(\is_string($was) && \is_string($ziel));

        $io->text(\sprintf('Frage „%s“ deutschlandweit und jeden Wert der Facetten einzeln ab (1 Anfrage pro Sekunde), Ziel: %s', $was, $ziel));
        $ergebnis = $this->probe->ausfuehren($ziel, $was);

        $io->text(\sprintf('Treffer insgesamt: %s', $ergebnis->maxErgebnisse ?? '?'));
        $io->table(
            ['Facette', 'Summe der Facette', 'Summe der Teilabfragen', 'Teilt genau'],
            array_map(
                static fn (string $facette, array $werte): array => [$facette, $werte[0], $werte[1], $werte[2] ? 'ja' : 'nein'],
                array_keys($ergebnis->facetten),
                $ergebnis->facetten,
            ),
        );
        $io->text(\sprintf('Einzelheiten pro Wert und kombinierte Teilabfrage: %s/%s', $ziel, BaAufteilungProbe::BERICHT));
        $io->note('Vor dem Commit durchsehen: Namen von Ansprechpartnern erkennt die Anonymisierung nur in typischen Wendungen.');

        if ([] !== $ergebnis->warnungen) {
            $io->warning($ergebnis->warnungen);

            return Command::FAILURE;
        }

        $io->success('Testdaten abgelegt.');

        return Command::SUCCESS;
    }
}
