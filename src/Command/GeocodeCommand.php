<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Geocoding\Geocoder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:geocode', description: 'Löst einen Ort oder eine PLZ in Deutschland in Koordinaten auf (mit Ortscache)')]
final class GeocodeCommand extends Command
{
    public function __construct(
        private readonly Geocoder $geocoder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('ort', InputArgument::REQUIRED, 'Ortsname oder PLZ, z. B. "Penzberg" oder "82377"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ort = $input->getArgument('ort');
        \assert(\is_string($ort));

        $ergebnis = $this->geocoder->geocode($ort);

        if (null !== $ergebnis->lat && null !== $ergebnis->lon) {
            $io->success(\sprintf('%s: lat %s, lon %s', $ort, $ergebnis->lat, $ergebnis->lon));

            return Command::SUCCESS;
        }

        $io->warning(\sprintf(
            '%s: unbekannt (%s)',
            $ort,
            $ergebnis->istFehler ? 'Nominatim nicht erreichbar, Antwort unerwartet oder keine Freigabe der Drossel, wird nicht gecacht' : 'kein Treffer',
        ));

        return Command::FAILURE;
    }
}
