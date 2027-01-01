<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Service\Ansprechpartner\GelesenerAnsprechpartner;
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
 * Die KI liest den Anzeigentext nach der Bewerbungsadresse und den Ansprechpartnern (#326, #331, Konzept § 4.12,
 * § 4.11, § 4.6):
 *
 * - **Wann:** für jeden Text, auch ohne jede Adresse: Nur so erkennt sie, ob die Anzeige eine Bewerbung per Mail
 *   ausschließt. Seit #331 auch, wenn die festen Regeln (#299) schon eine Bewerbungsadresse oder das Portal melden, denn
 *   dieselbe Antwort nennt die Ansprechpartner (F9); die Adresse der KI ändert dann nichts
 *   (Adressauswahl::anwendenImText()).
 * - **Ansprechpartner** (#331, F11, F12): höchstens 3 Personen mit Name, Rolle, E-Mail und Telefon, zuerst die fürs
 *   Bewerben oder Recruiting; nur, was wörtlich im Text steht (personen()).
 * - **Was an Anthropic geht:** Titel und Firma der Stelle, der ganze Anzeigentext, den der Jobsuchende sieht, und die
 *   Adressen, die die Regeln darin fanden, mit ihrer Einordnung und Zeile. Der Text kommt als JSON-Zeichenkette, die
 *   die Tags nicht schließen kann; der Prompt behandelt ihn als Inhalt (F3).
 * - **Weg:** wie die Auswahl in der Originalanzeige (LlmAdresswahl): über das Claude-Abo wartet das Lesen (Offen), über
 *   den API-Key nur den eigenen, nie über die KI-Freigabe; Modell LLM_MODELL; Verbrauch und Tageslimit für Anschreiben
 *   zählen den Call, über das Abo nicht. Liest die KI nur wegen der Ansprechpartner (#331), beginnt das über den
 *   API-Key nur bis zur Hälfte des Tageslimits für Anschreiben (nurWegenAnsprechpartnernErlaubt(), prüft der
 *   Aufrufer). Fehler wie dort: offen bei fehlendem Key, Tageslimit, Guthabenpause und vorübergehenden Fehlern, nach
 *   einem Fehler der Anfrage frühestens nach 24 Stunden wieder, gescheitert nur bei einer unbrauchbaren Antwort.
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

    public const int MAX_TOKENS = 1024;

    /** Höchstens so viele Ansprechpartner je Anzeige (F11) */
    public const int HOECHSTENS_PERSONEN = 3;

    /** Höchstlängen wie beim Anlegen von Hand (AnsprechpartnerAngaben) */
    private const int NAME_MAX = 200;
    private const int EMAIL_MAX = 254;
    private const int TELEFON_MAX = 50;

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
                'ansprechpartner' => [
                    'type' => 'array',
                    'maxItems' => self::HOECHSTENS_PERSONEN,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'rolle' => ['type' => 'string'],
                            'email' => ['type' => 'string'],
                            'telefon' => ['type' => 'string'],
                        ],
                        'required' => ['name', 'rolle', 'email', 'telefon'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['bewerbungsadresse', 'mail_ausgeschlossen', 'begruendung', 'ansprechpartner'],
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

    public function nurWegenAnsprechpartnernErlaubt(Sichtung $sichtung, bool $ueberApiKey = false): bool
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$ueberApiKey && $jobsuchender->wirksamAnschreibenUeber()->ueberAbo()) {
            return true;
        }

        // Weniger als die Hälfte verbraucht: Tageslimit − Rest < Tageslimit / 2
        return 2 * $this->llm->restAnschreibenHeute($jobsuchender) > $this->llm->tageslimitAnschreiben($jobsuchender);
    }

    public function anfrage(Sichtung $sichtung): ?LlmAnfrage
    {
        $ansicht = $sichtung->getStellenansicht();
        $text = $ansicht->getBeschreibung();
        if (null === $text || '' === trim($text)) {
            return null;
        }
        // Seit #331 auch, wenn die Regeln schon eine Bewerbungsadresse oder das Portal melden: wegen der Ansprechpartner
        $regeln = $this->textablage->fuerAnsicht($ansicht);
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
        // Fehlt die Liste ganz (etwa eine Antwort nach dem Schema von vor #331), nennt die Antwort keine Person
        $liste = $daten['ansprechpartner'] ?? [];
        if (!\is_string($adresse) || !\is_string($begruendung) || !\is_bool($ausgeschlossen) || !\is_array($liste)) {
            $this->logger->warning('Antwort zum Lesen des Anzeigentexts passt nicht zum Schema; das Lesen ist gescheitert.');

            return Adressauswahl::gescheitert();
        }
        $text = (string) $sichtung->getStellenansicht()->getBeschreibung();
        $suche = new Bewerbungsadresssuche();
        // Nur eine vollständige Adresse des Texts zählt, kein Stück davon (z. B. schutz@ aus datenschutz@ oder eine
        // abgeschnittene Domain): Die Regeln finden jede Adresse mit ihren Grenzen, auch verschleiert geschriebene.
        $funde = [...$this->textablage->fuerAnsicht($sichtung->getStellenansicht())->funde, ...$suche->imText($text)->funde];
        $personen = $this->personen($sichtung, $liste, $text, $funde);
        if ($ausgeschlossen) {
            return Adressauswahl::gewaehlt(null, $begruendung, mailAusgeschlossen: true, personen: $personen);
        }
        $adresse = mb_strtolower(trim($adresse));
        if ('' === $adresse) {
            return Adressauswahl::gewaehlt(null, $begruendung, personen: $personen);
        }
        if (\in_array($adresse, $suche->nieZumBewerben($text), true)) {
            $this->logger->warning('Die KI nannte im Anzeigentext von Sichtung {sichtung} eine Adresse für Datenschutz oder zum Teilen der Stelle; verworfen.', ['sichtung' => $sichtung->getId()]);

            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse für Datenschutz oder zum Teilen der Stelle; verworfen.', personen: $personen);
        }
        foreach ($funde as $fund) {
            if ($fund->adresse === $adresse) {
                return Adressauswahl::gewaehlt($adresse, $begruendung, fundstelle: $fund->fundstelle, personen: $personen);
            }
        }
        $this->logger->warning('Die KI nannte eine Adresse, die nicht im Anzeigentext von Sichtung {sichtung} steht; verworfen.', ['sichtung' => $sichtung->getId()]);

        return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die nicht im Anzeigentext steht; verworfen.', personen: $personen);
    }

    /**
     * Die Ansprechpartner aus der Antwort (#331, F11, F12), höchstens 3 in der Reihenfolge der KI: Steht der Name nicht
     * wörtlich im Text, wird die Person verworfen; stehen E-Mail oder Telefon nicht darin, entfallen nur sie. Ein Stück
     * reicht nicht: Der Name muss vollständig mit Wortgrenzen dastehen, die Nummer vollständig mit Ziffer-Grenzen
     * (beide ohne Rücksicht auf Leerzeichen und Umbrüche), die E-Mail muss ohne Groß- und Kleinschreibung eine der
     * vollständigen Adressen sein, die die Regeln im Text finden (auch aus einer verschleierten Schreibweise wie
     * „(at)“). Was die Form eines Ansprechpartners nicht erfüllt (gültige E-Mail, Telefon aus Ziffern, Höchstlängen
     * wie beim Anlegen von Hand), entfällt ebenso; eine zu lange Rolle wird gekürzt. Personen für Datenschutz oder die
     * Schwerbehindertenvertretung zählen nicht (F11); das sagt der Prompt, und eine solche Rolle wird hier zusätzlich
     * verworfen.
     *
     * @param array<mixed>     $liste
     * @param list<Adressfund> $funde die Adressen des Texts nach den Regeln
     *
     * @return list<GelesenerAnsprechpartner>
     */
    private function personen(Sichtung $sichtung, array $liste, string $text, array $funde): array
    {
        $ohneLeer = self::ohneLeerraum($text);
        $adressen = array_map(static fn (Adressfund $fund): string => $fund->adresse, $funde);
        $personen = [];
        $namen = [];
        $verworfen = 0;
        foreach ($liste as $eintrag) {
            if (\count($personen) >= self::HOECHSTENS_PERSONEN) {
                break;
            }
            $name = \is_array($eintrag) ? self::einzeilig($eintrag['name'] ?? null) : null;
            if (null === $name || mb_strlen($name) > self::NAME_MAX || !self::nameImText($name, $text)) {
                ++$verworfen;
                continue;
            }
            $rolle = self::einzeilig($eintrag['rolle'] ?? null);
            if (null !== $rolle && 1 === preg_match('/datenschutz|schwerbehindert/iu', $rolle)) {
                ++$verworfen;
                continue;
            }
            if (\in_array($name, $namen, true)) {
                continue;
            }
            $email = self::einzeilig($eintrag['email'] ?? null);
            $email = null === $email ? null : mb_strtolower($email);
            if (null !== $email && (mb_strlen($email) > self::EMAIL_MAX || false === filter_var($email, \FILTER_VALIDATE_EMAIL)
                || !\in_array($email, $adressen, true))) {
                $email = null;
            }
            $telefon = self::einzeilig($eintrag['telefon'] ?? null);
            if (null !== $telefon && (mb_strlen($telefon) > self::TELEFON_MAX || 1 !== preg_match('~^\+?[0-9 ()/.\-]*[0-9][0-9 ()/.\-]*$~', $telefon)
                || 1 !== preg_match('/(?<!\d)'.preg_quote(self::ohneLeerraum($telefon), '/').'(?!\d)/u', $ohneLeer))) {
                $telefon = null;
            }
            $namen[] = $name;
            $personen[] = new GelesenerAnsprechpartner($name, null === $rolle ? null : mb_substr($rolle, 0, self::NAME_MAX), $email, $telefon);
        }
        if ($verworfen > 0) {
            $this->logger->warning('Die KI nannte im Anzeigentext von Sichtung {sichtung} {anzahl} Personen, die nicht im Text stehen oder nicht zählen; verworfen.', ['sichtung' => $sichtung->getId(), 'anzahl' => $verworfen]);
        }

        return $personen;
    }

    /**
     * Steht der Name vollständig im Text, mit Wortgrenzen davor und dahinter? Leerzeichen und Umbrüche zählen nicht.
     */
    private static function nameImText(string $name, string $text): bool
    {
        $zeichen = mb_str_split(self::ohneLeerraum($name));
        $muster = implode('[\s\x{00A0}\x{2007}\x{202F}]*', array_map(static fn (string $z): string => preg_quote($z, '/'), $zeichen));

        return 1 === preg_match('/(?<![\p{L}\p{N}])'.$muster.'(?![\p{L}\p{N}])/u', $text);
    }

    private static function ohneLeerraum(string $text): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', $text);
    }

    /**
     * Einzeilig wie beim Anlegen von Hand; leer oder kein Text wird null.
     */
    private static function einzeilig(mixed $wert): ?string
    {
        if (!\is_string($wert)) {
            return null;
        }
        $wert = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/u', '', mb_scrub($wert, 'UTF-8'))));

        return '' === $wert ? null : $wert;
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
