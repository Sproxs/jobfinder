<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\LlmZweck;
use App\Repository\JobsuchenderRepository;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmPausiert;
use App\Service\Llm\Prompts;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prüft die LLM-Anbindung mit einer kurzen Testanfrage (Konzept § 4.6, #87). `--email` ist Pflicht (ADR 0006, Q2):
 * Der Call geht mit dem eigenen API-Key dieses Jobsuchenden raus, zählt wie jeder andere für sein Tageslimit und
 * steht als Testanfrage in seinen Einstellungen und in den Summen der Statusseite. Ohne gültigen Key bricht der
 * Befehl mit Hinweis ab.
 */
#[AsCommand(name: 'app:llm:probe', description: 'Schickt eine kurze Testanfrage an das LLM und zeigt Modell, Antwort und Tokens')]
final class LlmProbeCommand extends Command
{
    public const string EINGABE = 'Sag in einem Satz Hallo und nenne den Wochentag, den du für heute hältst.';

    /** @var array<string, mixed> */
    public const array SCHEMA = [
        'type' => 'object',
        'properties' => ['antwort' => ['type' => 'string']],
        'required' => ['antwort'],
        'additionalProperties' => false,
    ];

    private const int MAX_TOKENS = 200;

    public function __construct(
        private readonly Llm $llm,
        private readonly Prompts $prompts,
        private readonly JobsuchenderRepository $jobsuchenderRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('email', null, InputOption::VALUE_REQUIRED, 'Jobsuchender, mit dessen API-Key und Tageslimit der Call stattfindet (Pflicht)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = $input->getOption('email');
        \assert(null === $email || \is_string($email));
        if (null === $email || '' === trim($email)) {
            $io->error('Bitte --email=<E-Mail> angeben: Jeder LLM-Call geht mit dem API-Key eines Jobsuchenden raus und zählt für sein Tageslimit.');

            return Command::FAILURE;
        }
        $jobsuchender = $this->jobsuchenderRepository->findeMitEmail($email);
        if (null === $jobsuchender) {
            $io->error(\sprintf('Keinen Jobsuchenden mit der E-Mail %s gefunden.', $email));

            return Command::FAILURE;
        }
        // Die Testanfrage läuft über die Freigabe, sobald eine Funktion aktiv ist (#287)
        $zustand = $this->llm->zustand($jobsuchender, null);
        if (!$zustand->istBereit()) {
            $io->error(\sprintf('Für %s findet kein Call statt. %s', $jobsuchender->getEmail(), $zustand->hinweis()));

            return Command::FAILURE;
        }

        $prompt = $this->prompts->laden('probe');
        $io->text(\sprintf(
            'Modell laut LLM_MODELL: %s · noch %d von %d Calls heute (Tageslimit von %s)',
            $this->llm->modell(),
            $this->llm->restHeute($jobsuchender, null),
            $this->llm->tageslimit($jobsuchender, null),
            $jobsuchender->getEmail(),
        ));

        try {
            $antwort = $this->llm->anfragen(new LlmAnfrage($prompt->text, self::EINGABE, self::SCHEMA, LlmZweck::Probe, $jobsuchender, self::MAX_TOKENS));
        } catch (LlmPausiert $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } catch (LlmFehler $e) {
            $io->error('Testanfrage fehlgeschlagen: '.$e->getMessage());

            return Command::FAILURE;
        }

        $text = $antwort->daten['antwort'] ?? null;
        $io->definitionList(
            ['Modell' => $antwort->verbrauch->modell],
            ['Antwort' => \is_string($text) ? $text : json_encode($antwort->daten, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)],
            ['Input-Tokens' => (string) $antwort->verbrauch->inputTokens],
            ['Output-Tokens' => (string) $antwort->verbrauch->outputTokens],
        );
        $io->success('Die LLM-Anbindung funktioniert.');

        return Command::SUCCESS;
    }
}
