<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Anschreiben;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Repository\KandidatenprofilRepository;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\ClaudeAbo\AboErgebnis;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmAntwort;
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
 *
 * **Claude-Abo** (#306): Steht „Anschreiben schreiben über“ auf einem Abo-Wert, findet kein Call statt; der Schritt
 * wartet stattdessen auf die geplante Aufgabe im Claude-Abo (Anschreiben::aufAboWarten()). Sie holt die Anfrage über
 * aboAnfrage() ab und gibt das Ergebnis zurück (aboErgebnisUebernehmen()); es durchläuft dieselben Prüfungen wie eine
 * Antwort über den API-Key. Mit `ueberApiKey` geht der Schritt über den API-Key: nach einem Wechsel auf „API-Key“ wie
 * dort, samt KI-Freigabe; als Ersatz nach 4 Stunden (die Einstellung steht noch auf einem Abo-Wert) nur über den eigenen
 * gültigen Key, nie über die KI-Freigabe. Fehlt er, wartet der Schritt weiter auf das Abo (Frage 3 des PO vom
 * 30.12.2026).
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
        private AboAufgabeAnstossen $aboAufgabe,
    ) {
    }

    /**
     * @param bool $ueberApiKey auch bei einem Abo-Wert über den API-Key (Ersatz, #306)
     *
     * @return bool ob der Entwurf den Text ersetzt hat; false auch, wenn er nun auf das Claude-Abo wartet
     */
    public function entwerfen(Anschreiben $anschreiben, bool $ueberApiKey = false, ?AboErgebnis $abo = null): bool
    {
        $schritt = $this->schritt($anschreiben, null);

        return null !== $schritt && $this->ausfuehren($anschreiben, $schritt, $ueberApiKey, $abo);
    }

    /**
     * Überarbeitet den aktuellen Text nach der Anweisung des Jobsuchenden (#216).
     *
     * @return bool ob die Überarbeitung den Text ersetzt hat; false auch, wenn sie nun auf das Claude-Abo wartet
     */
    public function ueberarbeiten(Anschreiben $anschreiben, string $anweisung, bool $ueberApiKey = false, ?AboErgebnis $abo = null): bool
    {
        $schritt = $this->schritt($anschreiben, $anweisung);

        return null !== $schritt && $this->ausfuehren($anschreiben, $schritt, $ueberApiKey, $abo);
    }

    /**
     * Die Anfrage für den Schritt, der auf das Claude-Abo wartet (#306): Entwurf, oder mit Anweisung am Anschreiben
     * die Überarbeitung. null, wenn sie sich nicht bauen lässt; dann ist der Schritt gescheitert und nennt den Grund.
     */
    public function aboAnfrage(Anschreiben $anschreiben): ?LlmAnfrage
    {
        $anweisung = $this->anweisung($anschreiben);
        if (false === $anweisung) {
            return null;
        }
        $schritt = $this->schritt($anschreiben, $anweisung);

        $gebaut = null === $schritt ? null : $this->anfrage($anschreiben, $schritt);

        return null === $gebaut ? null : $gebaut[0];
    }

    /**
     * Übernimmt das Ergebnis aus dem Claude-Abo für den wartenden Schritt, mit denselben Prüfungen wie eine Antwort
     * über den API-Key (#306).
     *
     * @param array<string, mixed> $daten
     *
     * @return bool ob es den Text ersetzt hat; false, wenn es unbrauchbar war (dann nennt das Anschreiben den Grund)
     */
    public function aboErgebnisUebernehmen(Anschreiben $anschreiben, array $daten): bool
    {
        $anweisung = $this->anweisung($anschreiben);
        if (false === $anweisung) {
            return false;
        }
        $zweck = null === $anweisung ? LlmZweck::Anschreiben : LlmZweck::Ueberarbeiten;
        $schritt = $this->schritt($anschreiben, $anweisung);

        return null !== $schritt && $this->ausfuehren($anschreiben, $schritt, false, new AboErgebnis($zweck, $daten));
    }

    /**
     * Die entschlüsselte Anweisung einer angeforderten Überarbeitung; null bei einem Entwurf, false, wenn sie sich nicht
     * entschlüsseln lässt (dann ist der Schritt gescheitert).
     */
    private function anweisung(Anschreiben $anschreiben): string|false|null
    {
        $verschluesselt = $anschreiben->getAnweisung();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            return $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            $this->gescheitert($anschreiben, 'Die Anweisung ließ sich nicht entschlüsseln; der Text ist unverändert. Versuch es noch einmal.');

            return false;
        }
    }

    /**
     * Prompt, Zweck und Eingabe des Schritts: Entwurf ohne Anweisung, sonst Überarbeitung; null, wenn es nichts zu
     * überarbeiten gibt (dann ist der Schritt gescheitert).
     *
     * @return array{string, LlmZweck, \Closure(Kandidatenprofil): string}|null
     */
    private function schritt(Anschreiben $anschreiben, ?string $anweisung): ?array
    {
        $sichtung = $anschreiben->getSichtung();
        if (null === $anweisung) {
            return [
                self::PROMPT,
                LlmZweck::Anschreiben,
                fn (Kandidatenprofil $profil): string => $this->eingabe->fuer($profil, $sichtung->getStelle(), $this->ansprechpartner->liste($sichtung)),
            ];
        }
        $verschluesselt = $anschreiben->getText();
        try {
            $text = null === $verschluesselt ? '' : $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            $this->gescheitert($anschreiben, 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln; es gibt nichts zu überarbeiten.');

            return null;
        }
        if ('' === trim($text)) {
            $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_TEXT);

            return null;
        }
        $stelle = $sichtung->getStelle();

        return [
            self::PROMPT_UEBERARBEITEN,
            LlmZweck::Ueberarbeiten,
            fn (Kandidatenprofil $profil): string => $this->eingabe->fuerUeberarbeitung($profil, $stelle, $text, $anweisung),
        ];
    }

    /**
     * @param array{string, LlmZweck, \Closure(Kandidatenprofil): string} $schritt
     *
     * @return array{LlmAnfrage, int}|null Anfrage und Prompt-Version; null, wenn der Schritt gescheitert ist
     */
    private function anfrage(Anschreiben $anschreiben, array $schritt): ?array
    {
        [$promptName, $zweck, $eingabe] = $schritt;
        $jobsuchender = $anschreiben->getSichtung()->getJobsuchender();
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_KANDIDATENPROFIL);

            return null;
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);

            return null;
        }
        $prompt = $this->prompts->laden($promptName);

        return [new LlmAnfrage(
            $prompt->text,
            $eingabe($profil),
            self::SCHEMA,
            $zweck,
            $jobsuchender,
            self::MAX_TOKENS,
            $this->llm->modellAnschreiben(),
        ), $prompt->version];
    }

    /**
     * @param array{string, LlmZweck, \Closure(Kandidatenprofil): string} $schritt
     */
    private function ausfuehren(Anschreiben $anschreiben, array $schritt, bool $ueberApiKey, ?AboErgebnis $abo): bool
    {
        $sichtung = $anschreiben->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        $zweck = $schritt[1];
        $gebaut = $this->anfrage($anschreiben, $schritt);
        if (null === $gebaut) {
            return false;
        }
        [$anfrage, $promptVersion] = $gebaut;
        if (null === $abo && $jobsuchender->wirksamAnschreibenUeber()->ueberAbo()
            && (!$ueberApiKey || !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit())) {
            // Kein Call: Die geplante Aufgabe im Claude-Abo holt die Anfrage ab (#306); der Ersatz geht nur über den
            // eigenen gültigen Key, sonst wartet der Schritt weiter auf das Abo
            $anschreiben->aufAboWarten($this->uhr->now());
            $this->entityManager->flush();
            $this->aboAufgabe->anstossen($jobsuchender);

            return false;
        }

        if (null !== $abo) {
            if ($abo->zweck !== $zweck) {
                return $this->gescheitert($anschreiben, 'Das Ergebnis aus dem Claude-Abo passte nicht zum Auftrag; der Text ist unverändert. Versuch es noch einmal.');
            }
            $antwort = $abo->alsAntwort();
        } else {
            $antwort = $this->anfragen($anschreiben, $anfrage);
            if (null === $antwort) {
                return false;
            }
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
                'prompt_version' => $promptVersion,
            ]);

            return $this->gescheitert($anschreiben, null !== $abo
                ? 'Das Ergebnis aus dem Claude-Abo war unbrauchbar; der Text ist unverändert. Versuch es noch einmal.'
                : 'Die Antwort von Anthropic war unbrauchbar; der Text ist unverändert. Versuch es noch einmal.');
        }

        try {
            $verschluesselt = $this->verschluesselung->verschluesseln($text);
        } catch (ServerSchluesselFehlt) {
            return $this->gescheitert($anschreiben, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
        }
        if (LlmZweck::Ueberarbeiten === $zweck) {
            $anschreiben->ueberarbeitungUebernehmen($verschluesselt, $antwort->verbrauch->modell, $promptVersion, $this->uhr->now());
        } else {
            $anschreiben->entwurfUebernehmen($verschluesselt, $antwort->verbrauch->modell, $promptVersion, $this->uhr->now());
        }
        $this->entityManager->flush();

        return true;
    }

    /**
     * Der Call über den API-Key; null, wenn er nicht ging (dann nennt das Anschreiben den Grund).
     */
    private function anfragen(Anschreiben $anschreiben, LlmAnfrage $anfrage): ?LlmAntwort
    {
        $ueberBetreiber = $this->llm->zustand($anfrage->jobsuchender, KiFunktion::Anschreiben)->istUeberFreigabe();
        try {
            return $this->llm->anfragen($anfrage);
        } catch (TageslimitErreicht $e) {
            $this->gescheitert($anschreiben, \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht; der Text ist unverändert.', $e->tageslimit));
        } catch (GuthabenAufgebraucht $e) {
            $this->gescheitert($anschreiben, $e->ueberBetreiber ? Anschreibenverwaltung::GUTHABEN_BETREIBER : Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt.
            $this->gescheitert($anschreiben, self::meldung($fehler, $ueberBetreiber));
        }

        return null;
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
