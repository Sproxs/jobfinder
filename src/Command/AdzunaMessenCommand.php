<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Adzuna\AdzunaMessung;
use App\Service\Adzuna\AdzunaMesszeile;
use App\Service\Adzuna\AdzunaSuche;
use App\Service\Adzuna\AdzunaZugangFehlt;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:adzuna:messen',
    description: 'Misst, wie viele Anzeigen Adzuna für die aktiven Suchprofile zusätzlich bringen würde; speichert nichts',
)]
final class AdzunaMessenCommand extends Command
{
    private const int MAX_CALLS = 25;

    public function __construct(
        private readonly AdzunaMessung $messung,
        private readonly AdzunaSuche $suche,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('max-calls', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Abfragen an Adzuna', (string) self::MAX_CALLS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $maxCalls = $input->getOption('max-calls');
        if (!\is_string($maxCalls) || 1 !== preg_match('/^[1-9]\d*$/', $maxCalls)) {
            $io->error('--max-calls muss eine ganze Zahl ab 1 sein.');

            return Command::INVALID;
        }
        if (!$this->suche->istEingerichtet()) {
            $io->error((new AdzunaZugangFehlt())->getMessage());

            return Command::FAILURE;
        }

        $io->text(\sprintf('Frage Adzuna für alle aktiven Suchprofile ab (höchstens %s Calls). Gespeichert wird nichts.', $maxCalls));
        $ergebnis = $this->messung->messen((int) $maxCalls);

        $zeilen = array_map(static fn (AdzunaMesszeile $z): array => null === $z->fehler
            ? [$z->bezeichnung, $z->trefferzahl, $z->gelesen, $z->vorhanden, $z->neu, $z->gehaltGeschaetzt, $z->calls]
            : [$z->bezeichnung, 'Fehler: '.$z->fehler, '', '', '', '', $z->calls], $ergebnis->zeilen);
        $zeilen[] = new TableSeparator();
        $zeilen[] = ['Gesamt', $ergebnis->trefferzahlSumme, $ergebnis->gelesen, $ergebnis->vorhanden, $ergebnis->neu, $ergebnis->gehaltGeschaetzt, $ergebnis->calls];
        $io->table(['Abfrage', 'Treffer laut Adzuna', 'Gelesen', 'Vorhanden', 'Neu', 'Gehalt geschätzt', 'Calls'], $zeilen);

        $io->text([
            'Vorhanden: mit dem Fingerprint einer Stelle, die in den letzten 90 Tagen gesehen wurde. Gesamt zählt jede Anzeige einmal.',
            \sprintf('Calls verbraucht: %d von höchstens %s', $ergebnis->calls, $maxCalls),
        ]);
        if ($ergebnis->nichtGestellt() > 0) {
            $io->note(\sprintf('%d von %d Abfragen nicht gestellt%s.', $ergebnis->nichtGestellt(), $ergebnis->abfragenGesamt, $ergebnis->abgebrochen ? ' (Zugang abgelehnt, abgebrochen)' : ' (Limit --max-calls)'));
        }

        if ($ergebnis->abgebrochen) {
            $io->error('Adzuna hat den Zugang abgelehnt. ADZUNA_APP_ID und ADZUNA_APP_KEY prüfen (bin/wizard-server.sh).');

            return Command::FAILURE;
        }
        if ($ergebnis->hatFehler()) {
            $io->warning('Mindestens eine Abfrage ist gescheitert.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
