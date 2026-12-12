<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\BaLaufStarten;
use App\Repository\QuellenLaufRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaLauf;
use App\Service\Ba\BaVollAbgleichAbschluss;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Sichtenbilanz;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Gemeinsamer Ablauf von `app:ba:lauf` und `app:ba:voll-abgleich`: ohne Option den Lauf an den Worker geben,
 * mit `--sofort` alle Schritte im Befehl ausführen (auch das Sichten nach dem Zuordnen) und pro Abfrage das
 * Ergebnis zeigen. Nur das Bewerten neuer Treffer übernimmt auch dann der Worker (Konzept § 3).
 */
abstract class BaLaufAusfuehren extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly BaLauf $baLauf,
        private readonly QuellenLaufRepository $laeufe,
        private readonly StelleRepository $stellen,
        private readonly EntityManagerInterface $entityManager,
        private readonly Sichten $sichten,
        private readonly BaVollAbgleichAbschluss $vollAbgleichAbschluss,
    ) {
        parent::__construct();
    }

    abstract protected function art(): QuellenLaufArt;

    protected function configure(): void
    {
        $this->addOption('sofort', null, InputOption::VALUE_NONE, 'Im Befehl selbst ausführen und das Ergebnis zeigen, statt den Lauf an den Worker zu geben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $vollAbgleich = QuellenLaufArt::VollAbgleich === $this->art();
        $name = $vollAbgleich ? 'BA-Voll-Abgleich' : 'Regulärer BA-Lauf';

        if (!$input->getOption('sofort')) {
            $this->bus->dispatch(new BaLaufStarten($this->art()));
            $io->success($name.' an den Worker übergeben. Die Ergebnisse stehen auf der Statusseite (/status, nur für Admins).');

            return Command::SUCCESS;
        }

        $auftraege = $this->baLauf->starten($this->art());
        if ([] === $auftraege) {
            $io->warning('Keine aktiven Suchprofile, also keine BA-Abfragen.');
            if ($vollAbgleich) {
                $io->writeln(self::ohneLaufendeAbfrage($this->vollAbgleichAbschluss->ohneAbfragen()));
            }

            return Command::SUCCESS;
        }

        $ids = [];
        $gesichtet = new Sichtenbilanz();
        foreach ($auftraege as $auftrag) {
            $ids[] = $auftrag->quellenLaufId;
            $io->writeln(\sprintf(
                '%s (%s) …',
                $auftrag->abfrage->bezeichnung(),
                null === $auftrag->veroeffentlichtseit ? 'ohne Datumsgrenze' : 'veroeffentlichtseit='.$auftrag->veroeffentlichtseit,
            ));
            // Wie im Worker: Eine gescheiterte Abfrage hält die anderen nicht auf.
            try {
                $folge = $this->baLauf->suchen($auftrag);
                $sichten = null === $folge ? null : $this->baLauf->zuordnen($folge);
                if (null !== $sichten) {
                    $gesichtet->addieren($this->sichten->stellenSichten($sichten->stellenIds));
                }
            } catch (\Throwable $e) {
                if (!$this->entityManager->isOpen()) {
                    $io->error('Die Datenbankverbindung ist nach einem Fehler geschlossen: '.$e->getMessage());

                    return Command::FAILURE;
                }
                $this->baLauf->abbrechen($auftrag->quellenLaufId, $e->getMessage());
            }
        }

        // Nach der letzten Abfrage: Anzeigen, deren Abfragen alle nicht mehr laufen (nur im Voll-Abgleich)
        $ohneLaufendeAbfrage = $vollAbgleich ? $this->vollAbgleichAbschluss->nachLauf($ids[array_key_last($ids)]) : null;

        $this->entityManager->clear();
        $laeufe = array_values(array_filter(array_map($this->laeufe->find(...), $ids)));
        $io->table(
            $vollAbgleich
                ? ['Abfrage', 'Abgerufen', 'Neu', 'Aktualisiert', 'Verschwunden', 'Teilabfragen', 'Vollständig', 'Fehler']
                : ['Abfrage', 'Abgerufen', 'Neu', 'Aktualisiert', 'Vollständig', 'Fehler'],
            array_map(static fn (QuellenLauf $lauf): array => [
                $lauf->getAbfrage(),
                $lauf->getAbgerufen(),
                $lauf->getNeu(),
                $lauf->getAktualisiert(),
                ...($vollAbgleich ? [$lauf->getVerschwunden(), $lauf->getTeilabfragen()] : []),
                $lauf->istVollstaendig() ? 'ja' : 'nein',
                $lauf->getFehler() ?? '',
            ], $laeufe),
        );
        if ($vollAbgleich) {
            $io->writeln(self::ohneLaufendeAbfrage($ohneLaufendeAbfrage));
        }
        $io->writeln(\sprintf('Stellen insgesamt: %d', $this->stellen->count()));
        $io->writeln(\sprintf('Gesichtet: %d Sichtungen, %d neue Treffer, %d zurückgefallen', $gesichtet->sichtungen, $gesichtet->neueTreffer, $gesichtet->zurueckgefallen));

        $mitFehler = array_filter($laeufe, static fn (QuellenLauf $lauf): bool => null !== $lauf->getFehler());
        if ([] !== $mitFehler) {
            $io->error(\sprintf('%d von %d Abfragen mit Fehler.', \count($mitFehler), \count($laeufe)));

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d Abfragen abgeschlossen.', \count($laeufe)));

        return Command::SUCCESS;
    }

    /**
     * Getrennt von der Spalte „Verschwunden“ der Abfragen: Anzeigen, die verschwunden sind, weil ihre Abfragen
     * alle nicht mehr laufen (Konzept § 4.3). Null: Die Regel wurde nicht angewendet.
     */
    private static function ohneLaufendeAbfrage(?int $anzahl): string
    {
        return null === $anzahl
            ? 'Verschwunden, Abfrage läuft nicht mehr: nicht geprüft, weil der Voll-Abgleich unvollständig ist'
            : \sprintf('Verschwunden, Abfrage läuft nicht mehr: %d', $anzahl);
    }
}
