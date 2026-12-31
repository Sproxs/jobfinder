<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Bewerbungsadresse\Abrufausgang;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadresszaehlung;
use App\Service\Bewerbungsadresse\Bewerbungsadresszahlen;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Zählt über den Bestand, wie viele Treffer eine Bewerbungsadresse im Anzeigentext (#299, von der KI gelesen #326) und in
 * der Originalanzeige der Firma (#300) haben (Konzept § 4.12), ohne Adressen oder Links auszugeben. Ändert nichts.
 */
#[AsCommand(name: 'app:bewerbungsadressen:zaehlen', description: 'Zählt Treffer mit Bewerbungsadresse im Anzeigentext und in der Originalanzeige, ohne Adressen auszugeben')]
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
        $gesamt = $zahlen->treffer;
        $io->table(['Anzeigentext, gelesen von der KI', 'Treffer', 'Anteil'], [
            ['Bewerbungsadresse gewählt', $zahlen->gelesen('adresse'), self::anteil($zahlen->gelesen('adresse'), $gesamt)],
            ['keine eindeutige', $zahlen->gelesen('keine'), self::anteil($zahlen->gelesen('keine'), $gesamt)],
            ['Mail ausgeschlossen', $zahlen->gelesen('mail_ausgeschlossen'), self::anteil($zahlen->gelesen('mail_ausgeschlossen'), $gesamt)],
            ['steht aus', $zahlen->gelesen('aussteht'), self::anteil($zahlen->gelesen('aussteht'), $gesamt)],
            ['gescheitert', $zahlen->gelesen('gescheitert'), self::anteil($zahlen->gelesen('gescheitert'), $gesamt)],
            ['nicht gelesen', $zahlen->nichtGelesen(), self::anteil($zahlen->nichtGelesen(), $gesamt)],
        ]);
        $io->table(['Originalanzeige der Firma', 'Treffer', 'Anteil'], [
            [Abrufausgang::Gelesen->bezeichnung(), $zahlen->abgerufen(Abrufergebnis::Gelesen), self::anteil($zahlen->abgerufen(Abrufergebnis::Gelesen), $gesamt)],
            [Abrufausgang::RobotsVerboten->bezeichnung(), $zahlen->abgerufen(Abrufergebnis::RobotsVerboten), self::anteil($zahlen->abgerufen(Abrufergebnis::RobotsVerboten), $gesamt)],
            [Abrufausgang::Fehlgeschlagen->bezeichnung(), $zahlen->abgerufen(Abrufergebnis::Fehlgeschlagen), self::anteil($zahlen->abgerufen(Abrufergebnis::Fehlgeschlagen), $gesamt)],
            ['Nicht abgerufen', $zahlen->nichtAbgerufen(), self::anteil($zahlen->nichtAbgerufen(), $gesamt)],
            ['Bewerbungsadresse in der Originalanzeige', $zahlen->adresseOriginal, self::anteil($zahlen->adresseOriginal, $gesamt)],
            ['  davon Freemail (Originalanzeige)', $zahlen->freemailOriginal, self::anteil($zahlen->freemailOriginal, $gesamt)],
            ['Bewerbungslink (Formular)', $zahlen->bewerbungslink, self::anteil($zahlen->bewerbungslink, $gesamt)],
        ]);
        $webseite = [];
        foreach (Bewerbungsadresszahlen::WEBSEITEN as $ausgang => $bezeichnung) {
            $webseite[] = [$bezeichnung, $zahlen->aufWebseite($ausgang), self::anteil($zahlen->aufWebseite($ausgang), $gesamt)];
        }
        $webseite[] = ['nicht gesucht', $zahlen->nichtGesucht(), self::anteil($zahlen->nichtGesucht(), $gesamt)];
        $io->table(['Webseite der Firma', 'Treffer', 'Anteil'], $webseite);
        $keine = $gesamt - $zahlen->insgesamtText - $zahlen->insgesamtKi - $zahlen->insgesamtOriginal - $zahlen->insgesamtWebseite;
        $io->table(['Bewerbungsadresse insgesamt', 'Treffer', 'Anteil'], [
            ['aus dem Anzeigentext (feste Regeln)', $zahlen->insgesamtText, self::anteil($zahlen->insgesamtText, $gesamt)],
            ['aus dem Anzeigentext (von der KI gewählt)', $zahlen->insgesamtKi, self::anteil($zahlen->insgesamtKi, $gesamt)],
            ['aus der Originalanzeige der Firma', $zahlen->insgesamtOriginal, self::anteil($zahlen->insgesamtOriginal, $gesamt)],
            ['von der Webseite der Firma', $zahlen->insgesamtWebseite, self::anteil($zahlen->insgesamtWebseite, $gesamt)],
            ['keine Bewerbungsadresse', $keine, self::anteil($keine, $gesamt)],
        ]);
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
