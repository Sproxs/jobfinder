<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Geocoding\Ortsnachholung;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Holt sofort Orte ohne Koordinaten nach (#245), etwa für den Altbestand auf dem Server, ohne auf den täglichen Lauf
 * zu warten. Läuft im Befehl selbst; das Sichten der Stellen, deren Orte Koordinaten bekommen haben, übernimmt der
 * Worker (StellenSichten).
 */
#[AsCommand(name: 'app:orte:nachholen', description: 'Geocodiert sofort gespeicherte Orte ohne Koordinaten (höchstens GEOCODING_NACHHOLEN_LIMIT je Aufruf)')]
final class OrteNachholenCommand extends Command
{
    public function __construct(
        private readonly Ortsnachholung $nachholung,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Orte anfragen (Standard: GEOCODING_NACHHOLEN_LIMIT)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $limit = $input->getOption('limit');
        if (null !== $limit && (!\is_string($limit) || 1 !== preg_match('/^[1-9]\d*$/', $limit))) {
            $io->error('--limit muss eine ganze Zahl ab 1 sein.');

            return Command::INVALID;
        }

        $ergebnis = $this->nachholung->nachholen(null === $limit ? null : (int) $limit);

        $io->table(
            ['Versucht', 'Mit Koordinaten', 'Ohne Treffer', 'Technisch gescheitert', 'Auf den nächsten Lauf verschoben'],
            [[$ergebnis->versucht, $ergebnis->mitKoordinaten, $ergebnis->ohneTreffer, $ergebnis->gescheitert, $ergebnis->verschoben]],
        );
        $io->success('Orte nachgeholt. Die Stellen mit neuen Koordinaten sichtet der Worker.');

        return Command::SUCCESS;
    }
}
