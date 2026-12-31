<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Versandausgang;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Verschickt die versandfertigen automatischen Bewerbungen aller Konten mit eingeschaltetem Versand (#303, Konzept
 * § 4.12): im Probelauf an die eigene Adresse, echt an die Bewerbungsadresse, nach der letzten Prüfung vor dem Versand
 * und nie doppelt. Gibt nur Zahlen aus; scheitert eine Bewerbung unerwartet, laufen die übrigen weiter und der Befehl
 * endet mit Fehlercode. Automatisch prüft seit #333 jede Minute die Message BewerbungenVerschicken, was dran ist
 * (BewerbungenVerschickenMessageHandler); Beginn und Abstand (Versandabstand) gelten für diesen Befehl genauso. Vorher
 * macht der Befehl Bewerbungen mit nachgetragener Adresse wieder versandfertig, wie sonst der Lauf alle 15 Minuten.
 */
#[AsCommand(name: 'app:bewerbungen:verschicken', description: 'Verschickt versandfertige automatische Bewerbungen (Probelauf oder echt)')]
final class BewerbungenVerschickenCommand extends Command
{
    public function __construct(
        private readonly AutomatischeBewerbungVersand $versand,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $zahlen = $this->versand->offeneVerschicken();

        $io->table(['Bewerbungen', 'Anzahl'], array_map(
            static fn (Versandausgang $ausgang): array => [$ausgang->bezeichnung(), $zahlen[$ausgang->value] ?? 0],
            Versandausgang::cases(),
        ));
        $fehler = $zahlen[Versandausgang::Fehler->value] ?? 0;
        if ($fehler > 0) {
            $io->error(\sprintf('Fertig, aber %d mit Fehler (siehe Log); die übrigen sind verschickt.', $fehler));

            return Command::FAILURE;
        }
        $io->success('Fertig.');

        return Command::SUCCESS;
    }
}
