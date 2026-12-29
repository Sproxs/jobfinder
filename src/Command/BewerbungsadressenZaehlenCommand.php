<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadresszaehlung;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Zählt über den Bestand, wie viele Treffer eine Bewerbungsadresse im Anzeigentext haben (#299, Konzept § 4.12), ohne
 * Adressen auszugeben. Ändert nichts.
 */
#[AsCommand(name: 'app:bewerbungsadressen:zaehlen', description: 'Zählt Treffer mit Bewerbungsadresse im Anzeigentext, ohne Adressen auszugeben')]
final class BewerbungsadressenZaehlenCommand extends Command
{
    public function __construct(
        private readonly Bewerbungsadresszaehlung $zaehlung,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $zahlen = $this->zaehlung->zaehlen();

        $zeilen = [];
        foreach (Adressstand::cases() as $stand) {
            $zeilen[] = [$stand->bezeichnung(), $zahlen->anzahl($stand), self::anteil($zahlen->anzahl($stand), $zahlen->treffer)];
            if (Adressstand::Bewerbungsadresse === $stand) {
                $zeilen[] = ['  davon Freemail', $zahlen->freemail, self::anteil($zahlen->freemail, $zahlen->treffer)];
            }
        }
        $zeilen[] = ['Treffer gesamt', $zahlen->treffer, ''];
        $io->table(['Anzeigentext', 'Treffer', 'Anteil'], $zeilen);
        $io->table(['Eigene Angabe des Jobsuchenden', 'Treffer'], [
            ['Bewerbungsadresse geändert oder eingetragen', $zahlen->geaendert],
            ['Bewerbungsadresse entfernt', $zahlen->entfernt],
        ]);

        return Command::SUCCESS;
    }

    private static function anteil(int $anzahl, int $gesamt): string
    {
        return 0 === $gesamt ? '–' : number_format(100 * $anzahl / $gesamt, 0, ',', '.').' %';
    }
}
