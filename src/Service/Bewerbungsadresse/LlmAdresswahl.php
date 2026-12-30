<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\LlmPausiert;
use App\Service\Llm\Prompts;
use App\Service\StelleHinzufuegen\HttpUrl;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Auswahl der Bewerbungsadresse in der Originalanzeige per LLM-Call (Korrektur zu #300, Konzept § 4.12, § 4.6):
 *
 * - **Was an Anthropic geht:** Titel und Firma der Stelle und die in der Originalanzeige gefundenen Adressen, je mit
 *   ihrer Zeile und der Einordnung der festen Regeln aus #299, die schon an der Anzeige gespeichert sind; nicht die ganze
 *   Seite. So lässt sich die Anfrage für das Claude-Abo jederzeit neu bauen, ohne die Seite zu speichern.
 * - **Weg:** wie das Anschreiben nach „Anschreiben schreiben über“: über das Claude-Abo wartet die Auswahl (Offen) auf
 *   die geplante Aufgabe, über den API-Key nur den eigenen (LlmZweck::nurEigenerKey()), nie über die KI-Freigabe.
 *   Modell ist LLM_MODELL; Verbrauch und Tageslimit für Anschreiben zählen den Call wie Schreiben und Prüfen der
 *   automatischen Bewerbung, über das Abo nicht.
 * - **Nur gefundene Adressen** (Festlegung 1): Eine Adresse, die nicht unter den Funden steht, wird verworfen; dann gibt
 *   es aus der Originalanzeige keine Bewerbungsadresse (nur vorbereiten). Der Prompt behandelt den Text der Anzeige als
 *   Inhalt (Festlegung 3).
 * - **Fehler:** Ohne eigenen Key, im erreichten Tageslimit, in der Guthabenpause und bei vorübergehenden Fehlern des
 *   Anbieters bleibt die Auswahl offen und wird später nachgeholt (AboAuftraege::ersetzen()); eine unbrauchbare Antwort
 *   lässt sie scheitern, ohne Wiederholung.
 */
final readonly class LlmAdresswahl implements Adresswahl
{
    public const string PROMPT = 'bewerbungsadresse';

    public const int MAX_TOKENS = 512;

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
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
                'begruendung' => ['type' => 'string'],
            ],
            'required' => ['bewerbungsadresse', 'begruendung'],
            'additionalProperties' => false,
        ];
    }

    public function waehlen(Sichtung $sichtung, Originalanzeige $originalanzeige, bool $ueberApiKey = false): Adressauswahl
    {
        $anfrage = $this->anfrage($sichtung, $originalanzeige);
        if (null === $anfrage) {
            return Adressauswahl::regeln();
        }
        $jobsuchender = $sichtung->getJobsuchender();
        // Der Ersatz nach 4 Stunden geht nur über den eigenen gültigen Key; fehlt er, wartet die Auswahl weiter auf das Abo
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()
            && (!$ueberApiKey || !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit())) {
            $this->logger->info('Auswahl der Bewerbungsadresse für Sichtung {sichtung} wartet auf das Claude-Abo.', ['sichtung' => $sichtung->getId()]);

            return $this->offen($sichtung, $originalanzeige);
        }
        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (LlmPausiert) {
            return $this->offen($sichtung, $originalanzeige);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt
            return LlmFehlergrund::NichtEingerichtet === $fehler->grund || $fehler->grund->istVoruebergehend()
                ? $this->offen($sichtung, $originalanzeige)
                : Adressauswahl::gescheitert();
        }

        return $this->auswerten($originalanzeige, $antwort->daten);
    }

    public function anfrage(Sichtung $sichtung, Originalanzeige $originalanzeige): ?LlmAnfrage
    {
        $adressen = $originalanzeige->adressen;
        if (Abrufergebnis::Gelesen !== $originalanzeige->ergebnis || [] === $adressen->funde || $adressen->portalVerlangt) {
            return null;
        }
        $ansicht = $sichtung->getStellenansicht();
        $funde = array_map(static fn (Adressfund $fund): array => [
            'adresse' => $fund->adresse,
            'einordnung_der_regeln' => $fund->einordnung->bezeichnung(),
            'zeile' => $fund->fundstelle,
        ], $adressen->funde);
        $eingabe = implode("\n", [
            '<stelle>',
            '<titel>'.$ansicht->getTitel().'</titel>',
            '<firma>'.$ansicht->getFirma().'</firma>',
            '</stelle>',
            '',
            '<adressen>',
            // JSON_HEX_TAG: Eine Zeile der Seite kann den Tag nicht schließen
            json_encode($funde, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG),
            '</adressen>',
        ]);

        return new LlmAnfrage($this->prompts->laden(self::PROMPT)->text, $eingabe, self::schema(), LlmZweck::Bewerbungsadresse, $sichtung->getJobsuchender(), self::MAX_TOKENS);
    }

    public function auswerten(Originalanzeige $originalanzeige, array $daten): Adressauswahl
    {
        $adresse = $daten['bewerbungsadresse'] ?? null;
        $begruendung = $daten['begruendung'] ?? '';
        if (!\is_string($adresse) || !\is_string($begruendung)) {
            $this->logger->warning('Antwort zur Auswahl der Bewerbungsadresse passt nicht zum Schema; die Auswahl ist gescheitert.');

            return Adressauswahl::gescheitert();
        }
        $adresse = mb_strtolower(trim($adresse));
        if ('' === $adresse) {
            return Adressauswahl::gewaehlt(null, $begruendung);
        }
        if ($originalanzeige->adressen->istAndererZweck($adresse)) {
            $this->logger->warning('Die KI wählte eine Bewerbungsadresse, die die Regeln einem anderen Zweck zuordnen (auf {host}); verworfen.', ['host' => HttpUrl::host($originalanzeige->link)]);

            return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die die festen Regeln einem anderen Zweck zuordnen; verworfen.');
        }
        foreach ($originalanzeige->adressen->funde as $fund) {
            if ($fund->adresse === $adresse) {
                return Adressauswahl::gewaehlt($adresse, $begruendung);
            }
        }
        $this->logger->warning('Die KI wählte eine Bewerbungsadresse, die nicht in der Originalanzeige auf {host} steht; verworfen.', ['host' => HttpUrl::host($originalanzeige->link)]);

        return Adressauswahl::gewaehlt(null, 'Die KI nannte eine Adresse, die nicht in der Originalanzeige steht; verworfen.');
    }

    /**
     * Offen für das Konto dieses Treffers; wartete sie schon für ihn, bleibt es beim bisherigen Zeitpunkt.
     */
    private function offen(Sichtung $sichtung, Originalanzeige $originalanzeige): Adressauswahl
    {
        $bisher = $originalanzeige->auswahl;
        if ($bisher->istOffen() && $bisher->sichtungId === $sichtung->getId()) {
            return $bisher;
        }

        return Adressauswahl::offen((int) $sichtung->getId(), $this->uhr->now());
    }
}
