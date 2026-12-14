<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use App\Service\Sichtung\Sichten;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:sichten', description: 'Sichtet alle noch ausgeschriebenen Stellen und alle Treffer ab „Interessant“ neu')]
final class SichtenCommand extends Command
{
    public function __construct(
        private readonly JobsuchenderRepository $jobsuchenderRepository,
        private readonly Sichten $sichten,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('email', null, InputOption::VALUE_REQUIRED, 'Nur für den Jobsuchenden mit dieser E-Mail');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = $input->getOption('email');
        \assert(null === $email || \is_string($email));

        if (null !== $email) {
            $jobsuchender = $this->jobsuchenderRepository->findeMitEmail($email);
            if (null === $jobsuchender) {
                $io->error(\sprintf('Keinen Jobsuchenden mit der E-Mail %s gefunden.', $email));

                return Command::FAILURE;
            }
            $jobsuchende = [$jobsuchender];
        } else {
            /** @var list<Jobsuchender> $jobsuchende */
            $jobsuchende = $this->jobsuchenderRepository->findBy([], ['id' => 'ASC']);
        }

        if ([] === $jobsuchende) {
            $io->warning('Keine Jobsuchenden, nichts zu sichten.');

            return Command::SUCCESS;
        }

        $zeilen = [];
        $summe = [0, 0, 0];
        foreach ($jobsuchende as $jobsuchender) {
            // Sichten leert den EntityManager, die E-Mail also vorher merken
            $email = $jobsuchender->getEmail();
            if ($jobsuchender->istInLoeschfrist()) {
                $zeilen[] = [$email.' (in der Löschfrist, nicht gesichtet)', 0, 0, 0];

                continue;
            }
            if ($jobsuchender->istWartend()) {
                $zeilen[] = [$email.' (wartet auf die Zulassung, nicht gesichtet)', 0, 0, 0];

                continue;
            }
            $bilanz = $this->sichten->alleSichten($jobsuchender);
            $zeilen[] = [$email, $bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen];
            $summe[0] += $bilanz->sichtungen;
            $summe[1] += $bilanz->neueTreffer;
            $summe[2] += $bilanz->zurueckgefallen;
        }

        $io->table(['Jobsuchender', 'Sichtungen', 'Neue Treffer', 'Zurückgefallen'], $zeilen);
        $io->success(\sprintf('Sichtungen: %d, neue Treffer: %d, zurückgefallene Treffer: %d', ...$summe));

        return Command::SUCCESS;
    }
}
