<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Jobsuchender;
use App\Markdown\Klartext;
use App\Repository\AnzeigeRepository;
use App\Service\Geocoding\Ortssuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichten;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;

/**
 * Übernimmt die Stellen aus einer Mail an die Alert-Adresse eines Jobsuchenden (Konzept § 4.3, #251, #252, #253): je Stelle
 * eine private Anzeige des Empfängers, zugeordnet wie jede Anzeige (§ 4.4, Firma + Titel), danach für ihn gesichtet.
 *
 * - **Quelle** je Portal (z. B. „linkedin“), **externe ID** `<ID des Empfängers>:<Kennung der Stelle beim Portal>`: So
 *   hat jeder Jobsuchende seine eigene Anzeige, und dieselbe Stelle in einer späteren Mail an ihn aktualisiert die
 *   bestehende (§ 4.4 Punkt 1; vom PO am 25.12.2026 entschieden). Der Empfänger steht in „hinzugefügt von“.
 * - **Gespeichert** werden Titel, Firma, Orte und der gekürzte Link, auch in den Rohdaten, dazu Ausschnitt und Gehalt,
 *   wenn die Mail sie nennt (StepStone, Indeed), als Beschreibung der Anzeige und in den Rohdaten; nennt sie die
 *   Beschreibung der Stelle (Einzelvorschlag von StepStone, #320), steht die nach Ausschnitt und Gehalt ebenso dort
 *   (`rohdaten.beschreibung` als reiner Text). Aus dem Text der Mail wird dabei kein Markdown (Klartext). Ein Link, der sich nicht
 *   kürzen lässt (StepStone, Indeed), steht nur verschlüsselt in `Anzeige.originalLink`, nicht in `url` und nicht in den
 *   Rohdaten; verschlüsselt wird vor dem ersten Speichern, ohne LLM_KEY_SCHLUESSEL wird also nichts aus der Mail
 *   gespeichert. Die Zuordnung schreibt den Link im selben `flush` wie die Anzeige. Jeder Ort ist höchstens so lang wie `StellenOrt.label` (255 Zeichen); dafür sorgt der Parser des
 *   Portals.
 * - **Volle Beschreibung bleibt** (#320): Hat die Anzeige schon die Beschreibung der Stelle aus einem Einzelvorschlag und
 *   nennt eine spätere Mail (etwa ein Job-Alert) nur kurze Angaben, bleiben Titel, Beschreibung und Rohdaten der
 *   Anzeige; die Mail zählt nur als gesehen, samt neuem Link und Orten.
 * - **Ganze Anzeige bleibt** (#376): Hat der Jobsuchende die Anzeige mit der ganzen Anzeige vervollständigt, bleiben
 *   Titel, Beschreibung und Rohdaten bei jeder späteren Mail, auch bei einem Einzelvorschlag; die Mail zählt nur als
 *   gesehen (die Laufzeit von 30 Tagen zählt also weiter ab der letzten Mail), samt neuem Link und Orten.
 * - **Arbeitsmodell**, wenn die Mail eins nennt (#293), an der Anzeige (`Anzeige.arbeitsmodell`); es gilt nur für den
 *   Empfänger (Stelle::fuer()). Nennt eine spätere Mail keins, bleibt das bekannte.
 * - **Ort:** in Deutschland geocodiert (Ortssuche, auch eine reine PLZ); nennt die Mail nur „Deutschland“ oder
 *   „Home Office“, bleibt er ohne Koordinaten und gilt als im Umkreis (OrtAusMail). Scheitert das Geocoding technisch, bleibt der Ort vorerst
 *   ohne Koordinaten; der tägliche Nachhol-Job versucht ihn erneut.
 * - **Sichten** nur für den Empfänger, wie jede Anzeige (keine dauerhafte Aufnahme wie bei „Stelle hinzufügen“), mit
 *   Keyword-Ausnahme (§ 4.5). Für alle anderen ändert eine private Anzeige nichts; sie werden nicht neu gesichtet.
 */
final readonly class AnzeigenAusMail
{
    public function __construct(
        private Ortssuche $ortssuche,
        private Zuordnung $zuordnung,
        private Sichten $sichten,
        private ApiKeyVerschluesselung $verschluesselung,
        private AnzeigeRepository $anzeigen,
    ) {
    }

    /**
     * @param string               $quelle  Quelle des Portals, z. B. Anzeige::QUELLE_LINKEDIN
     * @param list<AngabenAusMail> $stellen
     *
     * @return array{neu: int, aktualisiert: int}
     *
     * @throws \App\Service\Llm\ServerSchluesselFehlt mit einem Originallink, aber ohne gültigen LLM_KEY_SCHLUESSEL;
     *                                                dann wird nichts gespeichert
     */
    public function uebernehmen(Jobsuchender $empfaenger, string $quelle, array $stellen): array
    {
        $empfaengerId = $empfaenger->getId() ?? throw new \LogicException('Der Empfänger ist gespeichert.');
        $verschluesselt = [];
        foreach ($stellen as $i => $angaben) {
            if (null !== $angaben->originalLink) {
                $verschluesselt[$i] = $this->verschluesselung->verschluesseln($angaben->originalLink);
            }
        }

        $zaehler = ['neu' => 0, 'aktualisiert' => 0];
        foreach ($stellen as $i => $angaben) {
            $externeId = $empfaengerId.':'.$angaben->externeId;
            $bestehende = $this->anzeigen->findOneBy(['quelle' => $quelle, 'externeId' => $externeId]);
            // Die ganze Anzeige (#376) ersetzt keine Mail, auch kein Einzelvorschlag; die Beschreibung aus einem
            // Einzelvorschlag (#320) ersetzt nur einer, der selbst eine nennt.
            $behalten = true === $bestehende?->hatGanzeAnzeige()
                || (null === $angaben->beschreibung && true === $bestehende?->hatVolleBeschreibungAusMail());
            $ergebnis = $this->zuordnung->zuordnen(new NormalisierteAnzeige(
                quelle: $quelle,
                externeId: $externeId,
                firma: $angaben->firma,
                titel: $behalten ? ($bestehende->getTitel() ?? $angaben->titel) : $angaben->titel,
                orte: array_map($this->ort(...), $angaben->orte()),
                url: $angaben->link,
                rohdaten: $behalten ? [] : self::rohdaten($angaben),
                beschreibung: $behalten ? $bestehende->getBeschreibung() : self::beschreibung($angaben),
                arbeitsmodell: $angaben->arbeitsmodell,
                hinzugefuegtVon: $empfaenger,
                originalLinkVerschluesselt: $verschluesselt[$i] ?? null,
            ));
            ++$zaehler[$ergebnis->istNeueAnzeige() ? 'neu' : 'aktualisiert'];

            $this->sichten->stelleSichtenFuer($empfaenger, $ergebnis->stelle());
        }

        return $zaehler;
    }

    /**
     * Was die Mail nennt, ohne den Originallink.
     *
     * @return array<string, string|list<string>>
     */
    private static function rohdaten(AngabenAusMail $angaben): array
    {
        $rohdaten = ['titel' => $angaben->titel, 'firma' => $angaben->firma, 'ort' => $angaben->ort];
        if (null !== $angaben->link) {
            $rohdaten['link'] = $angaben->link;
        }
        if ([] !== $angaben->ausschnitt) {
            $rohdaten['ausschnitt'] = $angaben->ausschnitt;
        }
        if (null !== $angaben->gehalt) {
            $rohdaten['gehalt'] = $angaben->gehalt;
        }
        if (null !== $angaben->beschreibung) {
            $rohdaten['beschreibung'] = $angaben->beschreibung;
        }

        return $rohdaten;
    }

    /**
     * Ausschnitt und Gehalt als Liste in Markdown, dahinter die Beschreibung der Stelle, wenn die Mail sie nennt; null,
     * wenn sie nichts davon nennt. Jede Zeile erscheint als Text, ohne Auszeichnung (Klartext).
     */
    private static function beschreibung(AngabenAusMail $angaben): ?string
    {
        $zeilen = null === $angaben->gehalt ? $angaben->ausschnitt : [...$angaben->ausschnitt, $angaben->gehalt];
        $teile = [];
        if ([] !== $zeilen) {
            $teile[] = implode("\n", array_map(static fn (string $zeile): string => '- '.Klartext::zeile($zeile), $zeilen));
        }
        if (null !== $angaben->beschreibung) {
            $teile[] = Klartext::alsMarkdown($angaben->beschreibung);
        }

        return [] === $teile ? null : implode("\n\n", $teile);
    }

    private function ort(string $angabe): NormalisierterOrt
    {
        $ort = OrtAusMail::zerlegen($angabe);
        if (OrtAusMail::istUnbekannt($angabe)) {
            return new NormalisierterOrt($ort->label);
        }
        $geocodierung = $this->ortssuche->suchen($ort->label, $ort->plz);

        return new NormalisierterOrt($ort->label, $ort->plz, $geocodierung->lat, $geocodierung->lon);
    }
}
