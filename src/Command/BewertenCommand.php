<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Bewertung;
use App\Repository\JobsuchenderRepository;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Llm\Llm;
use App\Service\Llm\TageslimitErreicht;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Bewertet Treffer ohne Bewertung gegen das Kandidatenprofil (Konzept § 4.6, #88), älteste zuerst und nicht bei
 * „Verworfen“ und „Absage“. Ist das Tageslimit erreicht, hört er auf; die übrigen Treffer bleiben unbewertet.
 * Mit `--zeigen` stehen Score, Begründung und Pro/Contra der neuen Bewertungen in einer Tabelle.
 */
#[AsCommand(name: 'app:bewerten', description: 'Bewertet Treffer ohne Bewertung gegen das Kandidatenprofil')]
final class BewertenCommand extends Command
{
    /** Breite der Spalte Begründung in der Tabelle von --zeigen */
    private const int BREITE_BEGRUENDUNG = 60;

    public function __construct(
        private readonly Llm $llm,
        private readonly Bewerten $bewerten,
        private readonly SichtungRepository $sichtungRepository,
        private readonly JobsuchenderRepository $jobsuchenderRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Nur die Treffer des Jobsuchenden mit dieser E-Mail')
            ->addOption('sichtung', null, InputOption::VALUE_REQUIRED, 'Nur den Treffer mit dieser ID (Sichtung)')
            ->addOption('anzahl', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Treffer bewerten')
            ->addOption('zeigen', null, InputOption::VALUE_NONE, 'Score, Begründung und Pro/Contra der neuen Bewertungen als Tabelle ausgeben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->llm->istEingerichtet()) {
            $io->error('LLM nicht eingerichtet: ANTHROPIC_API_KEY ist leer (siehe README, „LLM“).');

            return Command::FAILURE;
        }

        $anzahl = $this->positiveZahl($input, 'anzahl');
        $sichtungId = $this->positiveZahl($input, 'sichtung');
        if (false === $anzahl || false === $sichtungId) {
            $io->error('--anzahl und --sichtung brauchen eine ganze Zahl über 0.');

            return Command::FAILURE;
        }

        $jobsuchender = null;
        $email = $input->getOption('email');
        \assert(null === $email || \is_string($email));
        if (null !== $email) {
            $jobsuchender = $this->jobsuchenderRepository->findeMitEmail($email);
            if (null === $jobsuchender) {
                $io->error(\sprintf('Keinen Jobsuchenden mit der E-Mail %s gefunden.', $email));

                return Command::FAILURE;
            }
        }

        $treffer = $this->sichtungRepository->trefferOhneBewertung($jobsuchender, $sichtungId, $anzahl);
        if ([] === $treffer) {
            if (null !== $sichtungId) {
                $io->error(\sprintf('Sichtung %d ist kein Treffer ohne Bewertung%s (oder steht auf „Verworfen“ bzw. „Absage“).', $sichtungId, null === $jobsuchender ? '' : ' dieses Jobsuchenden'));

                return Command::FAILURE;
            }
            $io->success('Keine Treffer ohne Bewertung.');

            return Command::SUCCESS;
        }

        $io->text(\sprintf(
            '%d Treffer ohne Bewertung · Modell laut LLM_MODELL: %s · noch %d von %d Calls heute',
            \count($treffer),
            $this->llm->modell(),
            $this->llm->restHeute(),
            $this->llm->tageslimit(),
        ));

        /** @var list<Bewertung> $bewertungen */
        $bewertungen = [];
        /** @var list<string> $fehler */
        $fehler = [];
        /** @var array<string, true> $ohneKandidatenprofil E-Mails */
        $ohneKandidatenprofil = [];
        $zahlOhneKandidatenprofil = 0;
        $inputTokens = 0;
        $outputTokens = 0;
        $uebrig = 0;

        foreach ($treffer as $nummer => $sichtung) {
            try {
                $ergebnis = $this->bewerten->bewerten($sichtung);
            } catch (TageslimitErreicht $e) {
                $uebrig = \count($treffer) - $nummer;
                $io->warning(\sprintf('%s %d Treffer bleiben unbewertet.', $e->getMessage(), $uebrig));
                break;
            }

            $inputTokens += $ergebnis->verbrauch->inputTokens ?? 0;
            $outputTokens += $ergebnis->verbrauch->outputTokens ?? 0;

            if (null !== $ergebnis->bewertung) {
                $bewertungen[] = $ergebnis->bewertung;
            } elseif (Bewertungsausgang::Fehler === $ergebnis->ausgang) {
                $fehler[] = \sprintf('Sichtung %d (%s): %s', $sichtung->getId(), $sichtung->getStelle()->getTitel(), $ergebnis->fehler);
            } elseif (Bewertungsausgang::OhneKandidatenprofil === $ergebnis->ausgang) {
                $ohneKandidatenprofil[$sichtung->getJobsuchender()->getEmail()] = true;
                ++$zahlOhneKandidatenprofil;
            }
        }

        if ($input->getOption('zeigen') && [] !== $bewertungen) {
            $this->tabelle($io, $bewertungen);
        }

        $io->definitionList(
            ['Bewertet' => (string) \count($bewertungen)],
            ['Fehler' => (string) \count($fehler)],
            ['Ohne Kandidatenprofil' => (string) $zahlOhneKandidatenprofil],
            ['Wegen Tageslimit offen' => (string) $uebrig],
            ['Input-Tokens' => number_format($inputTokens, 0, ',', '.')],
            ['Output-Tokens' => number_format($outputTokens, 0, ',', '.')],
        );

        if ([] !== $ohneKandidatenprofil) {
            $io->note(\sprintf(
                'Ohne Kandidatenprofil oder mit leerem Lebenslauf wird nicht bewertet: %s',
                implode(', ', array_keys($ohneKandidatenprofil)),
            ));
        }

        if ([] !== $fehler) {
            $io->error(array_merge(['Nicht bewertet:'], $fehler));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<Bewertung> $bewertungen
     */
    private function tabelle(SymfonyStyle $io, array $bewertungen): void
    {
        $tabelle = $io->createTable();
        $tabelle->setHeaders(['Sichtung', 'Stelle', 'Score', 'Konfidenz', 'Begründung', 'Pro / Contra']);
        $tabelle->setColumnMaxWidth(1, 30);
        $tabelle->setColumnMaxWidth(4, self::BREITE_BEGRUENDUNG);
        $tabelle->setColumnMaxWidth(5, 40);

        foreach ($bewertungen as $nummer => $bewertung) {
            if ($nummer > 0) {
                $tabelle->addRow(new TableSeparator());
            }
            $stelle = $bewertung->getSichtung()->getStelle();
            $tabelle->addRow([
                (string) $bewertung->getSichtung()->getId(),
                $stelle->getTitel()."\n".$stelle->getFirma(),
                (string) $bewertung->getScore(),
                $bewertung->getKonfidenz()->bezeichnung(),
                $bewertung->getBegruendung(),
                implode("\n", array_merge(
                    array_map(static fn (string $pro): string => '+ '.$pro, $bewertung->getPro()),
                    array_map(static fn (string $contra): string => '− '.$contra, $bewertung->getContra()),
                )),
            ]);
        }

        $tabelle->render();
        $io->newLine();
    }

    /**
     * @return int|false|null null ohne Angabe, false bei einem ungültigen Wert
     */
    private function positiveZahl(InputInterface $input, string $option): int|false|null
    {
        $wert = $input->getOption($option);
        if (null === $wert) {
            return null;
        }
        if (!\is_string($wert) || 1 !== preg_match('/^[1-9]\d{0,8}$/', $wert)) {
            return false;
        }

        return (int) $wert;
    }
}
