<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\StellenOrt;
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
 * Die KI-Schritte der Suche auf der Webseite der Firma (#327, Konzept § 4.12, § 4.6):
 *
 * - **Suche** (Prompt `webseite-suchen`): nur als Abo-Auftrag; die geplante Aufgabe sucht mit der Websuche die Webseite
 *   und antwortet mit höchstens 3 Links (Startseite, Karriere, Kontakt) oder keinem. Sie bekommt nur Firmenname, Ort
 *   sowie Links und Mail-Domains aus der Anzeige, nichts vom Jobsuchenden (E2). Seiten öffnet sie nicht selbst.
 * - **Auswahl** (Prompt `bewerbungsadresse-webseite`): wie die Auswahl in der Originalanzeige (LlmAdresswahl): Titel und
 *   Firma der Stelle und die Adressen der Seiten mit Zeile, Einordnung der Regeln und Seite, seit #364 mit Überschrift
 *   des Abschnitts und höchstens 300 Zeichen vor und nach der Zeile (nicht die ganze Seite); Weg wie das Anschreiben,
 *   über den API-Key nur der eigene, Modell LLM_MODELL, im Verbrauch und im Tageslimit für Anschreiben. Es zählen
 *   Bewerbungs- und Personaladressen (E1); info@, kontakt@ und ähnliche nur, wenn die Seite Bewerbungen ausdrücklich
 *   dorthin erbittet (E7), was der Code an der Einordnung der festen Regeln prüft, nicht allein der Prompt. Bewerbungs-
 *   und Personaladressen nur für Fragen zur Bewerbung darf sie wählen (K5, #364; die Regeln ordnen sie dann als unklar
 *   ein, Bewerbungsadresssuche::imAdresstext()).
 * - **Fehler** wie bei LlmAdresswahl: offen bei fehlendem Key, Tageslimit, Guthabenpause und vorübergehenden Fehlern,
 *   nach einem Fehler der Anfrage 24 Stunden zurückgestellt, gescheitert nur bei einer unbrauchbaren Antwort.
 */
final readonly class LlmWebseitenwahl implements Webseitenwahl
{
    public const string PROMPT_SUCHE = 'webseite-suchen';

    public const string PROMPT_AUSWAHL = 'bewerbungsadresse-webseite';

    public const int MAX_TOKENS = 512;

    /** Lokalteile allgemeiner Adressen: Sie zählen nur, wenn die Seite Bewerbungen ausdrücklich dorthin erbittet (E7) */
    private const string ALLGEMEIN = '/^(info|kontakt|contact|office|mail|post|hallo|hello|service|zentrale|empfang|anfrage|anfragen)([._-].*)?@/';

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
    public static function schemaSuche(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'links' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => Webseitenabruf::HOECHSTENS_LINKS],
                'begruendung' => ['type' => 'string'],
            ],
            'required' => ['links', 'begruendung'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schemaAuswahl(): array
    {
        return LlmAdresswahl::schema();
    }

    public function suchanfrage(Sichtung $sichtung): LlmAnfrage
    {
        $ansicht = $sichtung->getStellenansicht();
        $json = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG;
        $eingabe = implode("\n", [
            '<firma>'.self::ohneTags($ansicht->getFirma()).'</firma>',
            '<ort>'.self::ohneTags(implode(', ', array_unique(array_map(static fn (StellenOrt $ort): string => $ort->getLabel(), $ansicht->getOrte())))).'</ort>',
            '<links_aus_der_anzeige>',
            json_encode(Firmenwebseite::linksAusAnzeige($ansicht), $json),
            '</links_aus_der_anzeige>',
            '<maildomains_aus_der_anzeige>',
            json_encode(Firmenwebseite::maildomainsAusAnzeige($this->textablage->fuerAnsicht($ansicht)), $json),
            '</maildomains_aus_der_anzeige>',
        ]);

        return new LlmAnfrage($this->prompts->laden(self::PROMPT_SUCHE)->text, $eingabe, self::schemaSuche(), LlmZweck::WebseiteSuchen, $sichtung->getJobsuchender(), self::MAX_TOKENS);
    }

    public function sucheAuswerten(array $daten): ?array
    {
        $links = $daten['links'] ?? null;
        if (!\is_array($links)) {
            $this->logger->warning('Antwort zur Suche nach der Webseite der Firma passt nicht zum Schema.');

            return null;
        }
        $erlaubt = [];
        foreach ($links as $link) {
            if (\is_string($link) && Firmenwebseite::istErlaubt(trim($link))) {
                $erlaubt[] = trim($link);
            }
        }

        return \array_slice(array_values(array_unique($erlaubt)), 0, Webseitenabruf::HOECHSTENS_LINKS);
    }

    public function waehlen(Sichtung $sichtung, Webseitensuche $suche, bool $ueberApiKey = false): Adressauswahl
    {
        $anfrage = $this->anfrage($sichtung, $suche);
        if (null === $anfrage) {
            return Adressauswahl::regeln();
        }
        $jobsuchender = $sichtung->getJobsuchender();
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()
            && (!$ueberApiKey || !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit())) {
            return $this->offen($sichtung, $suche);
        }
        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (LlmPausiert) {
            return $this->offen($sichtung, $suche);
        } catch (LlmFehler $fehler) {
            if (LlmFehlergrund::Anfrage === $fehler->grund) {
                $offen = $this->offen($sichtung, $suche);

                return Adressauswahl::offen((int) $offen->sichtungId, $offen->seit ?? $this->uhr->now(), $this->uhr->now()->modify(\sprintf('+%d hours', LlmAdresswahl::ANFRAGEFEHLER_PAUSE_STUNDEN)));
            }

            return LlmFehlergrund::NichtEingerichtet === $fehler->grund || LlmFehlergrund::Zugang === $fehler->grund || $fehler->grund->istVoruebergehend()
                ? $this->offen($sichtung, $suche)
                : Adressauswahl::gescheitert();
        }

        return $this->auswerten($suche, $antwort->daten);
    }

    public function anfrage(Sichtung $sichtung, Webseitensuche $suche): ?LlmAnfrage
    {
        $adressen = $suche->adressen;
        if (Webseitenstand::Abgerufen !== $suche->stand || [] === $adressen->funde || $adressen->portalVerlangt) {
            return null;
        }
        $ansicht = $sichtung->getStellenansicht();
        $funde = array_map(static fn (Adressfund $fund): array => [
            'adresse' => $fund->adresse,
            'einordnung_der_regeln' => $fund->einordnung->bezeichnung(),
            'zeile' => $fund->fundstelle,
            'seite' => $suche->fundseiten[$fund->adresse] ?? '',
            // #364, Regel 3: Überschrift des Abschnitts und höchstens 300 Zeichen davor und danach, nicht die ganze Seite
            'ueberschrift' => $fund->ueberschrift,
            'davor' => $fund->davor,
            'danach' => $fund->danach,
        ], $adressen->funde);
        $eingabe = implode("\n", [
            '<stelle>',
            '<titel>'.self::ohneTags($ansicht->getTitel()).'</titel>',
            '<firma>'.self::ohneTags($ansicht->getFirma()).'</firma>',
            '</stelle>',
            '',
            '<adressen>',
            // JSON_HEX_TAG: Eine Zeile der Seite kann den Tag nicht schließen
            json_encode($funde, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG),
            '</adressen>',
        ]);

        return new LlmAnfrage($this->prompts->laden(self::PROMPT_AUSWAHL)->text, $eingabe, self::schemaAuswahl(), LlmZweck::BewerbungsadresseWebseite, $sichtung->getJobsuchender(), self::MAX_TOKENS);
    }

    public function auswerten(Webseitensuche $suche, array $daten): Adressauswahl
    {
        $adresse = $daten['bewerbungsadresse'] ?? null;
        $begruendung = $daten['begruendung'] ?? '';
        if (!\is_string($adresse) || !\is_string($begruendung)) {
            $this->logger->warning('Antwort zur Auswahl der Bewerbungsadresse auf der Webseite passt nicht zum Schema; die Auswahl ist gescheitert.');

            return Adressauswahl::gescheitert();
        }
        $adresse = mb_strtolower(trim($adresse));
        if ('' === $adresse) {
            return Adressauswahl::gewaehlt(null, $begruendung);
        }
        $fund = null;
        foreach ($suche->adressen->funde as $kandidat) {
            if ($kandidat->adresse === $adresse) {
                $fund = $kandidat;
            }
        }
        if (null === $fund) {
            $this->logger->warning('Die KI wählte eine Bewerbungsadresse, die nicht auf der Webseite der Firma steht; verworfen.');

            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die nicht auf der Webseite der Firma steht; verworfen.');
        }
        if (Adresseinordnung::AndererZweck === $fund->einordnung) {
            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die die festen Regeln einem anderen Zweck zuordnen; verworfen.');
        }
        if (1 === preg_match(self::ALLGEMEIN, $adresse) && Adresseinordnung::ZumBewerben !== $fund->einordnung) {
            // E7: info@ und kontakt@ nur, wenn die Seite Bewerbungen ausdrücklich dorthin erbittet
            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine allgemeine Adresse, an die die Seite Bewerbungen nicht ausdrücklich erbittet; verworfen.');
        }

        return Adressauswahl::gewaehlt($adresse, $begruendung);
    }

    private function offen(Sichtung $sichtung, Webseitensuche $suche): Adressauswahl
    {
        $bisher = $suche->auswahl;
        if (Webseitenstand::Abgerufen === $suche->stand && $bisher->istOffen() && $bisher->sichtungId === $sichtung->getId()) {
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
