<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Llm\TageslimitErreicht;
use Psr\Log\LoggerInterface;

/**
 * „Vorausfüllen“ beim Hinzufügen einer Stelle per Text (Konzept § 4.3 „Manuell“, Ausnahme in ADR 0002): Ein LLM-Call
 * mit dem Prompt `prompts/vorausfuellen.md` liest Firma, Titel, Orte und Beschreibung aus dem eingefügten Text. Der
 * Call geht über Llm, also mit dem eigenen API-Key des Jobsuchenden, zählt als Zweck „vorausfüllen“ in sein
 * Tageslimit und steht im LlmVerbrauch.
 *
 * Bei aufgebrauchtem Guthaben fragt es trotzdem jedes Mal bei Anthropic an (#285). Ist das Tageslimit erreicht, lehnt
 * Anthropic wegen Guthaben ab, ist kein gültiger Key da, scheitert der Call oder ist die Antwort unbrauchbar, kommen leere Angaben mit dem Text als Beschreibung und ein Hinweis, warum. Das ist kein
 * Fehler: Der Jobsuchende füllt das Formular dann von Hand aus.
 */
final readonly class Vorausfuellen
{
    public const string PROMPT = 'vorausfuellen';

    public const string GUTHABEN_AUFGEBRAUCHT = 'Anthropic meldet, dass das Guthaben aufgebraucht ist. Lade Guthaben in der Claude Console auf und versuch es danach gleich noch einmal.';

    /** Höchstlänge des eingefügten Texts in Zeichen; begrenzt die Tokens eines Calls */
    public const int MAX_TEXT = 50000;

    /** Die Antwort enthält die ganze Beschreibung; das braucht mehr Tokens als eine Bewertung */
    private const int MAX_TOKENS = 8192;

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private LoggerInterface $logger,
    ) {
    }

    public function vorausfuellen(Jobsuchender $jobsuchender, string $text): Vorausfuellung
    {
        $text = trim($text);
        $prompt = $this->prompts->laden(self::PROMPT);
        $anfrage = new LlmAnfrage(
            $prompt->text,
            "<anzeige>\n".$text."\n</anzeige>",
            Vorausfuellantwort::SCHEMA,
            LlmZweck::Vorausfuellen,
            $jobsuchender,
            self::MAX_TOKENS,
        );

        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (TageslimitErreicht $e) {
            return Vorausfuellung::nichtVorausgefuellt($text, \sprintf('Dein Tageslimit für LLM-Calls ist erreicht (%d pro Tag), morgen geht es wieder.', $e->tageslimit));
        } catch (GuthabenAufgebraucht) {
            return Vorausfuellung::nichtVorausgefuellt($text, self::GUTHABEN_AUFGEBRAUCHT);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt. Die Meldung nennt nie den Key.
            return Vorausfuellung::nichtVorausgefuellt($text, LlmFehlergrund::NichtEingerichtet === $fehler->grund
                ? $this->llm->zustand($jobsuchender, KiFunktion::Vorausfuellen)->hinweis()
                : 'Das Vorausfüllen hat nicht geklappt ('.$fehler->grund->bezeichnung().').');
        }

        try {
            $angaben = Vorausfuellantwort::pruefen($antwort->daten);
        } catch (UngueltigeVorausfuellantwort $fehler) {
            // Ohne die Antwort selbst, wie bei der Bewertung
            $this->logger->warning('Vorausfüllen für Jobsuchenden {jobsuchender} ungültig: {fehler}', [
                'jobsuchender' => $jobsuchender->getId(),
                'fehler' => $fehler->getMessage(),
                'modell' => $antwort->verbrauch->modell,
                'prompt_version' => $prompt->version,
            ]);

            return Vorausfuellung::nichtVorausgefuellt($text, 'Das Vorausfüllen hat nicht geklappt (unbrauchbare Antwort).');
        }

        if ('' === $angaben->beschreibung) {
            $angaben = new StellenAngaben($angaben->firma, $angaben->titel, $angaben->orte, $text, null);
        }

        return Vorausfuellung::vorausgefuellt($angaben);
    }
}
