<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Bewerbungsadresse\Abrufausgang;
use App\Service\Bewerbungsadresse\Originalanzeigenlauf;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sucht für passende Treffer die Bewerbungsadresse in der verlinkten Originalanzeige der Firma (#300, Konzept § 4.12),
 * wenn der Anzeigentext keine nennt: höchstens ein Abruf je Anzeige, gedrosselt, mit Beachtung der robots.txt. Gibt nur
 * Zahlen aus, keine Adressen und keine Links. Automatisch läuft der Abruf seit #304 alle 15 Minuten
 * (AutomatischBewerbenMessageHandler) und vor dem Anstoßen einer Vorbereitung.
 */
#[AsCommand(name: 'app:originalanzeigen:abrufen', description: 'Ruft für passende Treffer die Originalanzeige der Firma ab und sucht dort die Bewerbungsadresse')]
final class OriginalanzeigenAbrufenCommand extends Command
{
    public const int STANDARD_HOECHSTENS = 100;

    public function __construct(
        private readonly Originalanzeigenlauf $lauf,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hoechstens', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Originalanzeigen abrufen', (string) self::STANDARD_HOECHSTENS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hoechstens = $input->getOption('hoechstens');
        if (!\is_string($hoechstens) || 1 !== preg_match('/^[1-9]\d{0,5}$/', $hoechstens)) {
            $io->error('--hoechstens muss eine ganze Zahl ab 1 sein.');

            return Command::INVALID;
        }

        $zahlen = $this->lauf->laufen((int) $hoechstens);

        $io->table(['Treffer', 'Anzahl'], array_map(
            static fn (Abrufausgang $ausgang): array => [$ausgang->bezeichnung(), $zahlen[$ausgang->value] ?? 0],
            Abrufausgang::cases(),
        ));
        if (($zahlen[Abrufausgang::OhneSchluessel->value] ?? 0) > 0) {
            $io->warning('Ohne LLM_KEY_SCHLUESSEL ruft der Jobfinder keine Originalanzeigen ab, weil er das Ergebnis nicht verschlüsselt speichern kann.');
        }
        $io->success('Fertig. Die Bewerbungsadressen zählt app:bewerbungsadressen:zaehlen.');

        return Command::SUCCESS;
    }
}
