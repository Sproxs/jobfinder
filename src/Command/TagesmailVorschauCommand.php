<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\JobsuchenderRepository;
use App\Service\Tagesmail\Tagesmail;
use App\Service\Tagesmail\Tagesmailauswahl;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Schickt einem Jobsuchenden die Tagesmail mit seinen neuen Treffern als Vorschau (Konzept § 4.8, #259), so wie sie
 * später regelmäßig kommt: an die Adresse seines Kontos, standardmäßig mit den Treffern der letzten 24 Stunden, mit
 * `--seit=JJJJ-MM-TT` ab 00:00 dieses Tages (Zeitzone von PHP), mit dem Mindest-Score des Kontos (#261). Oben stehen
 * wie in der regelmäßigen Mail die Termine von heute bis zum Tag der nächsten Mail (#263), unabhängig von `--seit`,
 * darunter die Funkstille, die die nächste Tagesmail melden würde (#264). Ändert nichts in der Datenbank; kein Treffer
 * gilt danach als geprüft, keine Funkstille als gemeldet. Gibt es weder neue Treffer noch Termine noch Funkstille, sagt
 * der Befehl das und schickt nichts.
 */
#[AsCommand(name: 'app:tagesmail:vorschau', description: 'Schickt einem Jobsuchenden die Tagesmail mit seinen neuen Treffern als Vorschau')]
final class TagesmailVorschauCommand extends Command
{
    public function __construct(
        private readonly JobsuchenderRepository $jobsuchenderRepository,
        private readonly Tagesmailauswahl $auswahl,
        private readonly Tagesmail $tagesmail,
        private readonly ClockInterface $uhr,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Jobsuchender, an dessen Adresse die Vorschau geht (Pflicht)')
            ->addOption('seit', null, InputOption::VALUE_REQUIRED, 'Treffer ab diesem Tag (JJJJ-MM-TT); ohne Angabe die der letzten 24 Stunden');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = $input->getOption('email');
        \assert(null === $email || \is_string($email));
        if (null === $email || '' === trim($email)) {
            $io->error('Bitte --email=<E-Mail> angeben.');

            return Command::FAILURE;
        }
        $jobsuchender = $this->jobsuchenderRepository->findeMitEmail($email);
        if (null === $jobsuchender) {
            $io->error(\sprintf('Keinen Jobsuchenden mit der E-Mail %s gefunden.', $email));

            return Command::FAILURE;
        }

        $seitAngabe = $input->getOption('seit');
        \assert(null === $seitAngabe || \is_string($seitAngabe));
        if (null === $seitAngabe) {
            $seit = $this->uhr->now()->modify('-24 hours');
        } else {
            $seit = \DateTimeImmutable::createFromFormat('!Y-m-d', $seitAngabe, new \DateTimeZone(date_default_timezone_get()));
            $fehler = \DateTimeImmutable::getLastErrors();
            if (false === $seit || (false !== $fehler && ($fehler['warning_count'] > 0 || $fehler['error_count'] > 0))) {
                $io->error('--seit braucht ein Datum im Format JJJJ-MM-TT, z. B. 2026-12-24.');

                return Command::FAILURE;
            }
        }

        $inhalt = $this->auswahl->auswaehlen($jobsuchender, $seit, $jobsuchender->getTagesmailMindestScore());
        if ($inhalt->istLeer()) {
            $io->success(\sprintf('Keine neuen Treffer und nichts sonst zu melden für %s seit %s. Es wurde keine Mail verschickt.', $jobsuchender->getEmail(), $seit->format('d.m.Y H:i')));

            return Command::SUCCESS;
        }

        $this->tagesmail->senden($jobsuchender, $inhalt);
        $io->success(\sprintf(
            'Tagesmail mit %d Terminen und %d neuen Treffern (%d einzeln)%s an %s verschickt, Treffer seit %s.',
            \count($inhalt->termine),
            $inhalt->anzahl(),
            \count($inhalt->einzeln),
            ([] === $inhalt->funkstille ? '' : \sprintf(', dazu %d mit Funkstille,', \count($inhalt->funkstille)))
                .(null === $inhalt->bewertungsausfall ? '' : \sprintf(' mit Hinweis auf %d Treffer, die auf ihre Bewertung warten,', $inhalt->bewertungsausfall->anzahl)),
            $jobsuchender->getEmail(),
            $seit->format('d.m.Y H:i'),
        ));

        return Command::SUCCESS;
    }
}
