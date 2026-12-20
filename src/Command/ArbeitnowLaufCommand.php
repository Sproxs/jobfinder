<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\QuellenLauf;
use App\Message\ArbeitnowLaufStarten;
use App\Repository\QuellenLaufRepository;
use App\Service\Arbeitnow\ArbeitnowLauf;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Sichtenbilanz;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Startet sofort einen Arbeitnow-Lauf (Konzept § 4.3): ohne Option an den Worker, mit `--sofort` im Befehl selbst,
 * samt Sichten nach dem Zuordnen. Das Bewerten neuer Treffer übernimmt auch dann der Worker (Konzept § 3).
 */
#[AsCommand(name: 'app:arbeitnow:lauf', description: 'Startet sofort einen Arbeitnow-Lauf (Feed abrufen, passende Anzeigen zuordnen)')]
final class ArbeitnowLaufCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ArbeitnowLauf $arbeitnowLauf,
        private readonly QuellenLaufRepository $laeufe,
        private readonly EntityManagerInterface $entityManager,
        private readonly Sichten $sichten,
        private readonly ManagerRegistry $doctrine,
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
            $this->bus->dispatch(new ArbeitnowLaufStarten());
            $io->success('Arbeitnow-Lauf an den Worker übergeben. Das Ergebnis steht auf der Statusseite (/status, nur für Admins).');

            return Command::SUCCESS;
        }

        $auftrag = $this->arbeitnowLauf->starten();
        $gesichtet = new Sichtenbilanz();
        $ausnahme = null;
        try {
            $sichten = $this->arbeitnowLauf->abrufen($auftrag);
            if (null !== $sichten) {
                $gesichtet->addieren($this->sichten->stellenSichten($sichten->stellenIds));
            }
        } catch (\Throwable $e) {
            $ausnahme = $e;
            // Ein Datenbankfehler schließt den EntityManager; zum Abschließen des Laufs braucht es einen neuen
            // (wie in QuellenLaufAbbrechen). Sonst stünde der Lauf dauerhaft als „läuft oder abgebrochen“.
            if (!$this->entityManager->isOpen()) {
                $this->doctrine->resetManager();
            }
            // Tut nichts, wenn der Lauf schon beendet war (etwa wenn erst das Sichten scheitert).
            $this->arbeitnowLauf->abbrechen($auftrag->quellenLaufId, $e->getMessage());
        }

        $this->entityManager->clear();
        $lauf = $this->laeufe->find($auftrag->quellenLaufId);
        if (!$lauf instanceof QuellenLauf) {
            $io->error('Der Quellenlauf ist verschwunden.');

            return Command::FAILURE;
        }
        $io->table(
            ['Abgerufen', 'Neu', 'Aktualisiert', 'Übersprungen', 'Nicht passend', 'Vollständig', 'Fehler'],
            [[
                $lauf->getAbgerufen(),
                $lauf->getNeu(),
                $lauf->getAktualisiert(),
                $lauf->getUebersprungen(),
                $lauf->getNichtPassend(),
                $lauf->istVollstaendig() ? 'ja' : 'nein',
                $lauf->getFehler() ?? '',
            ]],
        );
        $io->writeln(\sprintf('Gesichtet: %d Sichtungen, %d neue Treffer, %d zurückgefallen', $gesichtet->sichtungen, $gesichtet->neueTreffer, $gesichtet->zurueckgefallen));

        if (null !== $lauf->getFehler()) {
            $io->error('Arbeitnow-Lauf mit Fehler: '.$lauf->getFehler());

            return Command::FAILURE;
        }
        if (null !== $ausnahme) {
            // Der Lauf selbst ist fehlerfrei beendet, gescheitert ist das Sichten danach.
            $io->error('Sichten nach dem Arbeitnow-Lauf gescheitert: '.$ausnahme->getMessage());

            return Command::FAILURE;
        }
        $io->success('Arbeitnow-Lauf abgeschlossen.');

        return Command::SUCCESS;
    }
}
