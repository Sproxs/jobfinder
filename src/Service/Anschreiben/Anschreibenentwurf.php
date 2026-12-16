<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Anschreiben;
use App\Entity\LlmZweck;
use App\Repository\KandidatenprofilRepository;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Llm\ServerSchluesselFehlt;
use App\Service\Llm\TageslimitErreicht;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Schreibt im Worker den Entwurf eines Anschreibens (Konzept § 4.11, #215): ein LLM-Call mit `prompts/anschreiben.md`
 * und dem Modell für Anschreiben (LLM_MODELL_ANSCHREIBEN), Zweck `anschreiben`. Die Eingabe baut Anschreibeneingabe
 * aus Kandidatenprofil, Stelle, den entschlüsselten Ansprechpartnern des Treffers und Musteranschreiben.
 *
 * Ein brauchbarer Entwurf ersetzt den Text. Scheitert der Call oder ist die Antwort unbrauchbar, bleibt der bisherige
 * Text unverändert und das Anschreiben nennt den Grund; den Call protokolliert Llm trotzdem (Tageslimit, Verbrauch).
 * Nichts wird wiederholt oder nachgeholt: Der Jobsuchende fordert bei Bedarf neu an.
 */
final readonly class Anschreibenentwurf
{
    public const string PROMPT = 'anschreiben';

    /** Obergrenze für die Antwort; ein Anschreiben hat etwa 250 bis 400 Wörter */
    public const int MAX_TOKENS = 4096;

    /** Längster Text, der als Entwurf gilt */
    public const int MAX_ZEICHEN = 20000;

    /** JSON-Schema der Antwort */
    public const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'anschreiben' => ['type' => 'string'],
        ],
        'required' => ['anschreiben'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private KandidatenprofilRepository $kandidatenprofile,
        private Anschreibeneingabe $eingabe,
        private Ansprechpartnerverwaltung $ansprechpartner,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool ob der Entwurf den Text ersetzt hat
     */
    public function entwerfen(Anschreiben $anschreiben): bool
    {
        $sichtung = $anschreiben->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_KANDIDATENPROFIL);
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
        }

        $prompt = $this->prompts->laden(self::PROMPT);
        $anfrage = new LlmAnfrage(
            $prompt->text,
            $this->eingabe->fuer($profil, $sichtung->getStelle(), $this->ansprechpartner->liste($sichtung)),
            self::SCHEMA,
            LlmZweck::Anschreiben,
            $jobsuchender,
            self::MAX_TOKENS,
            $this->llm->modellAnschreiben(),
        );

        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (TageslimitErreicht $e) {
            return $this->gescheitert($anschreiben, \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht; der Text ist unverändert.', $e->tageslimit));
        } catch (GuthabenAufgebraucht) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt.
            return $this->gescheitert($anschreiben, self::meldung($fehler));
        }

        $text = $antwort->daten['anschreiben'] ?? null;
        $text = \is_string($text) ? Anschreibenverwaltung::normalisiert($text) : '';
        if ('' === $text || mb_strlen($text) > self::MAX_ZEICHEN) {
            // Ohne die Antwort selbst: Sie kann Angaben aus dem Lebenslauf wiedergeben.
            $this->logger->warning('Anschreiben-Entwurf für Sichtung {sichtung} unbrauchbar: {fehler}', [
                'sichtung' => $sichtung->getId(),
                'fehler' => '' === $text ? 'kein Text' : 'zu lang',
                'modell' => $antwort->verbrauch->modell,
                'prompt_version' => $prompt->version,
            ]);

            return $this->gescheitert($anschreiben, 'Die Antwort von Anthropic war unbrauchbar; der Text ist unverändert. Versuch es noch einmal.');
        }

        try {
            $verschluesselt = $this->verschluesselung->verschluesseln($text);
        } catch (ServerSchluesselFehlt) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
        }
        $anschreiben->entwurfUebernehmen($verschluesselt, $antwort->verbrauch->modell, $prompt->version, $this->uhr->now());
        $this->entityManager->flush();

        return true;
    }

    private function gescheitert(Anschreiben $anschreiben, string $grund): bool
    {
        $anschreiben->entwurfGescheitert($grund);
        $this->entityManager->flush();

        return false;
    }

    /**
     * Für den Jobsuchenden: was schiefging, ohne Einzelheiten des Anbieters.
     */
    private static function meldung(LlmFehler $fehler): string
    {
        return match ($fehler->grund) {
            LlmFehlergrund::NichtEingerichtet => $fehler->getMessage(),
            LlmFehlergrund::Zugang => 'Anthropic hat deinen API-Key abgewiesen. Hinterlege in den Einstellungen einen neuen; der Text ist unverändert.',
            LlmFehlergrund::Netz, LlmFehlergrund::Ratenlimit, LlmFehlergrund::Serverfehler => 'Anthropic war gerade nicht erreichbar oder überlastet; der Text ist unverändert. Versuch es später noch einmal.',
            default => 'Anthropic hat keinen brauchbaren Entwurf geliefert ('.$fehler->grund->bezeichnung().'); der Text ist unverändert. Versuch es noch einmal.',
        };
    }
}
