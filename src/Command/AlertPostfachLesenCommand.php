<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\NichtErkannteMails;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Liest das Alert-Postfach sofort, wie es der Scheduler alle 30 Minuten tut (Konzept § 4.3, #250), und löscht
 * abgelaufene nicht erkannte Mails.
 */
#[AsCommand(name: 'app:alert-postfach:lesen', description: 'Liest das Alert-Postfach sofort (Mails zuordnen, nicht erkannte aufheben)')]
final class AlertPostfachLesenCommand extends Command
{
    public function __construct(
        private readonly AlertPostfachZugang $zugang,
        private readonly AlertPostfachLauf $lauf,
        private readonly NichtErkannteMails $nichtErkannteMails,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $abgelaufen = $this->nichtErkannteMails->abgelaufeneLoeschen();
        $io->writeln(\sprintf('Abgelaufene nicht erkannte Mails gelöscht: %d', $abgelaufen));

        if (!$this->zugang->istEingerichtet()) {
            $io->warning('Das Alert-Postfach ist nicht eingerichtet (ALERT_POSTFACH_HOST, ALERT_POSTFACH_BENUTZER, ALERT_POSTFACH_PASSWORT, ALERT_DOMAIN in .env.local). Nichts gelesen.');

            return Command::SUCCESS;
        }

        $lauf = $this->lauf->lesen();
        if (null === $lauf) {
            $io->warning('Es läuft schon ein Lauf über das Alert-Postfach. Nichts gelesen.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Abgerufen', 'Verworfen', 'Vollständig', 'Fehler'],
            [[$lauf->getAbgerufen(), $lauf->getUebersprungen(), $lauf->istVollstaendig() ? 'ja' : 'nein', $lauf->getFehler() ?? '']],
        );
        if (null !== $lauf->getFehler()) {
            $io->error('Lauf über das Alert-Postfach mit Fehler.');

            return Command::FAILURE;
        }
        $io->success('Alert-Postfach gelesen.');

        return Command::SUCCESS;
    }
}
