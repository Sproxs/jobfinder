<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\LlmPausiert;
use App\Service\Llm\Prompts;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Die KI liest den Anzeigentext nach der Bewerbungsadresse (#326, Konzept § 4.12, § 4.6):
 *
 * - **Wann:** für einen Text, in dem die festen Regeln (#299) keine Bewerbungsadresse erkennen und der kein Portal
 *   verlangt, auch ohne jede Adresse: Nur so erkennt sie, ob die Anzeige eine Bewerbung per Mail ausschließt.
 * - **Was an Anthropic geht:** Titel und Firma der Stelle, der ganze Anzeigentext, den der Jobsuchende sieht, und die
 *   Adressen, die die Regeln darin fanden, mit ihrer Einordnung und Zeile. Der Text kommt als JSON-Zeichenkette, die
 *   die Tags nicht schließen kann; der Prompt behandelt ihn als Inhalt (F3).
 * - **Weg:** wie die Auswahl in der Originalanzeige (LlmAdresswahl): über das Claude-Abo wartet das Lesen (Offen), über
 *   den API-Key nur den eigenen, nie über die KI-Freigabe; Modell LLM_MODELL; Verbrauch und Tageslimit für Anschreiben
 *   zählen den Call, über das Abo nicht. Fehler wie dort: offen bei fehlendem Key, Tageslimit, Guthabenpause und
 *   vorübergehenden Fehlern, nach einem Fehler der Anfrage frühestens nach 24 Stunden wieder, gescheitert nur bei einer
 *   unbrauchbaren Antwort.
 * - **Nur, was im Text steht** (F3): Eine Adresse, die nicht vollständig im Text steht (die Regeln finden jede Adresse
 *   mit ihren Grenzen), wird verworfen, auch ein Stück einer längeren Adresse, ebenso eine Datenschutz-Adresse oder
 *   ein Link zum Teilen der Stelle (Bewerbungsadresssuche::nieZumBewerben(): Lokalteil, Datenschutz im Satz oder davor in
 *   ihrem Block, Teilen in ihrer Zeile oder davor in ihrem Block), damit das nicht allein am Prompt hängt; steht
 *   Datenschutz nur in einem anderen Absatz weiter oben, hängt es am Prompt. Schließt die Anzeige Mail aus, gilt keine
 *   Adresse (E4).
 */
final readonly class LlmTextwahl implements Textwahl
{
    public const string PROMPT = 'bewerbungsadresse-anzeigentext';

    public const int MAX_TOKENS = 512;

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private Bewerbungsadressenablage $textablage,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        private AboAufgabeAnstossen $aboAufgabe,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'bewerbungsadresse' => ['type' => 'string'],
                'mail_ausgeschlossen' => ['type' => 'boolean'],
                'begruendung' => ['type' => 'string'],
            ],
            'required' => ['bewerbungsadresse', 'mail_ausgeschlossen', 'begruendung'],
            'additionalProperties' => false,
        ];
    }

    public function waehlen(Sichtung $sichtung, ?Adressauswahl $bisher = null, bool $ueberApiKey = false): Adressauswahl
    {
        $anfrage = $this->anfrage($sichtung);
        if (null === $anfrage) {
            return Adressauswahl::regeln();
        }
        $jobsuchender = $sichtung->getJobsuchender();
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()
            && (!$ueberApiKey || !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit())) {
            $this->logger->info('Lesen des Anzeigentexts für Sichtung {sichtung} wartet auf das Claude-Abo.', ['sichtung' => $sichtung->getId()]);

            return $this->offen($sichtung, $bisher);
        }
        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (LlmPausiert) {
            return $this->offen($sichtung, $bisher);
        } catch (LlmFehler $fehler) {
            return match (true) {
                LlmFehlergrund::Anfrage === $fehler->grund => $this->zurueckgestellt($sichtung, $bisher),
                LlmFehlergrund::NichtEingerichtet === $fehler->grund, LlmFehlergrund::Zugang === $fehler->grund, $fehler->grund->istVoruebergehend() => $this->offen($sichtung, $bisher),
                default => Adressauswahl::gescheitert(),
            };
        }

        return $this->auswerten($sichtung, $antwort->daten);
    }

    public function anfrage(Sichtung $sichtung): ?LlmAnfrage
    {
        $ansicht = $sichtung->getStellenansicht();
        $text = $ansicht->getBeschreibung();
        if (null === $text || '' === trim($text)) {
            return null;
        }
        $regeln = $this->textablage->fuerAnsicht($ansicht);
        if ($regeln->portalVerlangt || Adressstand::Bewerbungsadresse === $regeln->stand()) {
            return null;
        }
        $funde = array_map(static fn (Adressfund $fund): array => [
            'adresse' => $fund->adresse,
            'einordnung_der_regeln' => $fund->einordnung->bezeichnung(),
            'zeile' => $fund->fundstelle,
        ], $regeln->funde);
        $json = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG;
        $eingabe = implode("\n", [
            '<stelle>',
            // Wie beim Text (JSON_HEX_TAG): Titel und Firma können die Tags nicht schließen
            '<titel>'.self::ohneTags($ansicht->getTitel()).'</titel>',
            '<firma>'.self::ohneTags($ansicht->getFirma()).'</firma>',
            '</stelle>',
            '',
            '<anzeigentext>',
            // JSON_HEX_TAG: Der Text der Anzeige kann den Tag nicht schließen
            json_encode($text, $json),
            '</anzeigentext>',
            '',
            '<adressen_der_regeln>',
            json_encode($funde, $json),
            '</adressen_der_regeln>',
        ]);

        return new LlmAnfrage($this->prompts->laden(self::PROMPT)->text, $eingabe, self::schema(), LlmZweck::BewerbungsadresseText, $sichtung->getJobsuchender(), self::MAX_TOKENS);
    }

    public function auswerten(Sichtung $sichtung, array $daten): Adressauswahl
    {
        $adresse = $daten['bewerbungsadresse'] ?? null;
        $begruendung = $daten['begruendung'] ?? null;
        $ausgeschlossen = $daten['mail_ausgeschlossen'] ?? null;
        if (!\is_string($adresse) || !\is_string($begruendung) || !\is_bool($ausgeschlossen)) {
            $this->logger->warning('Antwort zum Lesen des Anzeigentexts passt nicht zum Schema; das Lesen ist gescheitert.');

            return Adressauswahl::gescheitert();
        }
        if ($ausgeschlossen) {
            return Adressauswahl::gewaehlt(null, $begruendung, mailAusgeschlossen: true);
        }
        $adresse = mb_strtolower(trim($adresse));
        if ('' === $adresse) {
            return Adressauswahl::gewaehlt(null, $begruendung);
        }
        $text = (string) $sichtung->getStellenansicht()->getBeschreibung();
        $suche = new Bewerbungsadresssuche();
        if (\in_array($adresse, $suche->nieZumBewerben($text), true)) {
            $this->logger->warning('Die KI nannte im Anzeigentext von Sichtung {sichtung} eine Adresse für Datenschutz oder zum Teilen der Stelle; verworfen.', ['sichtung' => $sichtung->getId()]);

            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse für Datenschutz oder zum Teilen der Stelle; verworfen.');
        }
        // Nur eine vollständige Adresse des Texts zählt, kein Stück davon (z. B. schutz@ aus datenschutz@ oder eine
        // abgeschnittene Domain): Die Regeln finden jede Adresse mit ihren Grenzen, auch verschleiert geschriebene.
        $funde = [...$this->textablage->fuerAnsicht($sichtung->getStellenansicht())->funde, ...$suche->imText($text)->funde];
        foreach ($funde as $fund) {
            if ($fund->adresse === $adresse) {
                return Adressauswahl::gewaehlt($adresse, $begruendung, fundstelle: $fund->fundstelle);
            }
        }
        $this->logger->warning('Die KI nannte eine Adresse, die nicht im Anzeigentext von Sichtung {sichtung} steht; verworfen.', ['sichtung' => $sichtung->getId()]);

        return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die nicht im Anzeigentext steht; verworfen.');
    }

    /**
     * Nach einem Fehler der Anfrage: offen, über den API-Key erst nach LlmAdresswahl::ANFRAGEFEHLER_PAUSE_STUNDEN wieder.
     */
    private function zurueckgestellt(Sichtung $sichtung, ?Adressauswahl $bisher): Adressauswahl
    {
        $offen = $this->offen($sichtung, $bisher);

        return Adressauswahl::offen((int) $offen->sichtungId, $offen->seit ?? $this->uhr->now(), $this->uhr->now()->modify(\sprintf('+%d hours', LlmAdresswahl::ANFRAGEFEHLER_PAUSE_STUNDEN)));
    }

    /**
     * Offen für das Konto dieses Treffers; wartete es schon für ihn, bleibt es beim bisherigen Zeitpunkt.
     */
    private function offen(Sichtung $sichtung, ?Adressauswahl $bisher): Adressauswahl
    {
        if (null !== $bisher && $bisher->istOffen() && $bisher->sichtungId === $sichtung->getId()) {
            return $bisher;
        }
        if ($sichtung->getJobsuchender()->wirksamAnschreibenUeber()->ueberAbo()) {
            $this->aboAufgabe->anstossen($sichtung->getJobsuchender());
        }

        return Adressauswahl::offen((int) $sichtung->getId(), $this->uhr->now());
    }

    private static function ohneTags(string $wert): string
    {
        return str_replace(['<', '>'], ['\\u003C', '\\u003E'], $wert);
    }
}
