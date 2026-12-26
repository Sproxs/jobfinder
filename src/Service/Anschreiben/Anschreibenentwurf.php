<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Anschreiben;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Repository\KandidatenprofilRepository;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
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
 * Läuft der Call über die KI-Freigabe (#288), sprechen die Meldungen zu Guthaben und abgewiesenem Key vom Betreiber.
 * Nichts wird wiederholt oder nachgeholt: Der Jobsuchende fordert bei Bedarf neu an.
 *
 * Überarbeiten per Anweisung (#216) läuft genauso, mit `prompts/anschreiben-ueberarbeiten.md`, demselben Modell und
 * Tageslimit, Zweck `ueberarbeiten`, und ohne Ansprechpartner. Eine brauchbare Überarbeitung ersetzt den Text, der
 * bisherige wird zur vorigen Fassung.
 */
final readonly class Anschreibenentwurf
{
    public const string PROMPT = 'anschreiben';

    public const string PROMPT_UEBERARBEITEN = 'anschreiben-ueberarbeiten';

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

        return $this->ausfuehren(
            $anschreiben,
            self::PROMPT,
            LlmZweck::Anschreiben,
            fn (Kandidatenprofil $profil): string => $this->eingabe->fuer($profil, $sichtung->getStelle(), $this->ansprechpartner->liste($sichtung)),
        );
    }

    /**
     * Überarbeitet den aktuellen Text nach der Anweisung des Jobsuchenden (#216).
     *
     * @return bool ob die Überarbeitung den Text ersetzt hat
     */
    public function ueberarbeiten(Anschreiben $anschreiben, string $anweisung): bool
    {
        $verschluesselt = $anschreiben->getText();
        try {
            $text = null === $verschluesselt ? '' : $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            return $this->gescheitert($anschreiben, 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln; es gibt nichts zu überarbeiten.');
        }
        if ('' === trim($text)) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_TEXT);
        }
        $stelle = $anschreiben->getSichtung()->getStelle();

        return $this->ausfuehren(
            $anschreiben,
            self::PROMPT_UEBERARBEITEN,
            LlmZweck::Ueberarbeiten,
            fn (Kandidatenprofil $profil): string => $this->eingabe->fuerUeberarbeitung($profil, $stelle, $text, $anweisung),
        );
    }

    /**
     * @param \Closure(Kandidatenprofil): string $eingabe
     */
    private function ausfuehren(Anschreiben $anschreiben, string $promptName, LlmZweck $zweck, \Closure $eingabe): bool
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

        $prompt = $this->prompts->laden($promptName);
        $anfrage = new LlmAnfrage(
            $prompt->text,
            $eingabe($profil),
            self::SCHEMA,
            $zweck,
            $jobsuchender,
            self::MAX_TOKENS,
            $this->llm->modellAnschreiben(),
        );

        $ueberBetreiber = $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->istUeberFreigabe();
        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (TageslimitErreicht $e) {
            return $this->gescheitert($anschreiben, \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht; der Text ist unverändert.', $e->tageslimit));
        } catch (GuthabenAufgebraucht $e) {
            return $this->gescheitert($anschreiben, $e->ueberBetreiber ? Anschreibenverwaltung::GUTHABEN_BETREIBER : Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt.
            return $this->gescheitert($anschreiben, self::meldung($fehler, $ueberBetreiber));
        }

        $text = $antwort->daten['anschreiben'] ?? null;
        $text = \is_string($text) ? Anschreibenverwaltung::normalisiert($text) : '';
        if ('' === $text || mb_strlen($text) > self::MAX_ZEICHEN) {
            // Ohne die Antwort selbst: Sie kann Angaben aus dem Lebenslauf wiedergeben.
            $this->logger->warning('Anschreiben ({zweck}) für Sichtung {sichtung} unbrauchbar: {fehler}', [
                'zweck' => $zweck->value,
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
        if (LlmZweck::Ueberarbeiten === $zweck) {
            $anschreiben->ueberarbeitungUebernehmen($verschluesselt, $antwort->verbrauch->modell, $prompt->version, $this->uhr->now());
        } else {
            $anschreiben->entwurfUebernehmen($verschluesselt, $antwort->verbrauch->modell, $prompt->version, $this->uhr->now());
        }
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
    private static function meldung(LlmFehler $fehler, bool $ueberBetreiber): string
    {
        return match ($fehler->grund) {
            LlmFehlergrund::NichtEingerichtet => $fehler->getMessage(),
            LlmFehlergrund::Zugang => $ueberBetreiber
                ? 'Anthropic hat den API-Key des Betreibers abgewiesen; die KI über den Betreiber ruht, bis er einen gültigen hinterlegt. Der Text ist unverändert.'
                : 'Anthropic hat deinen API-Key abgewiesen. Hinterlege in den Einstellungen einen neuen; der Text ist unverändert.',
            LlmFehlergrund::Netz, LlmFehlergrund::Ratenlimit, LlmFehlergrund::Serverfehler => 'Anthropic war gerade nicht erreichbar oder überlastet; der Text ist unverändert. Versuch es später noch einmal.',
            default => 'Anthropic hat keine brauchbare Antwort geliefert ('.$fehler->grund->bezeichnung().'); der Text ist unverändert. Versuch es noch einmal.',
        };
    }
}
