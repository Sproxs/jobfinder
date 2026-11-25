<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\QuellenLauf;
use App\Message\BaLaufStarten;
use App\Repository\QuellenLaufRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaLauf;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:ba:lauf', description: 'Startet sofort einen regulären BA-Lauf (Suche, Details, Zuordnung für alle aktiven Suchprofile)')]
final class BaLaufCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly BaLauf $baLauf,
        private readonly QuellenLaufRepository $laeufe,
        private readonly StelleRepository $stellen,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('sofort', null, InputOption::VALUE_NONE, 'Im Befehl selbst ausführen und das Ergebnis zeigen, statt den Lauf an den Worker zu geben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->getOption('sofort')) {
            $this->bus->dispatch(new BaLaufStarten());
            $io->success('Regulärer BA-Lauf an den Worker übergeben. Die Ergebnisse stehen auf der Statusseite (/status).');

            return Command::SUCCESS;
        }

        $auftraege = $this->baLauf->starten();
        if ([] === $auftraege) {
            $io->warning('Keine aktiven Suchprofile, also keine BA-Abfragen.');

            return Command::SUCCESS;
        }

        $ids = [];
        foreach ($auftraege as $auftrag) {
            $ids[] = $auftrag->quellenLaufId;
            $io->writeln(\sprintf('%s (veroeffentlichtseit=%d) …', $auftrag->abfrage->bezeichnung(), $auftrag->veroeffentlichtseit));
            // Wie im Worker: Eine gescheiterte Abfrage hält die anderen nicht auf.
            try {
                $folge = $this->baLauf->suchen($auftrag);
                if (null !== $folge) {
                    $this->baLauf->zuordnen($folge);
                }
            } catch (\Throwable $e) {
                if (!$this->entityManager->isOpen()) {
                    $io->error('Die Datenbankverbindung ist nach einem Fehler geschlossen: '.$e->getMessage());

                    return Command::FAILURE;
                }
                $this->baLauf->abbrechen($auftrag->quellenLaufId, $e->getMessage());
            }
        }

        $this->entityManager->clear();
        $laeufe = array_values(array_filter(array_map($this->laeufe->find(...), $ids)));
        $io->table(
            ['Abfrage', 'Abgerufen', 'Neu', 'Aktualisiert', 'Vollständig', 'Fehler'],
            array_map(static fn (QuellenLauf $lauf): array => [
                $lauf->getAbfrage(),
                $lauf->getAbgerufen(),
                $lauf->getNeu(),
                $lauf->getAktualisiert(),
                $lauf->istVollstaendig() ? 'ja' : 'nein',
                $lauf->getFehler() ?? '',
            ], $laeufe),
        );
        $io->writeln(\sprintf('Stellen insgesamt: %d', $this->stellen->count()));

        $mitFehler = array_filter($laeufe, static fn (QuellenLauf $lauf): bool => null !== $lauf->getFehler());
        if ([] !== $mitFehler) {
            $io->error(\sprintf('%d von %d Abfragen mit Fehler.', \count($mitFehler), \count($laeufe)));

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d Abfragen abgeschlossen.', \count($laeufe)));

        return Command::SUCCESS;
    }
}
