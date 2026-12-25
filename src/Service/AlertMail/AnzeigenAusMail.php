<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Jobsuchender;
use App\Service\Geocoding\Ortssuche;
use App\Service\Sichtung\Sichten;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;

/**
 * Übernimmt die Stellen aus einer Mail an die Alert-Adresse eines Jobsuchenden (Konzept § 4.3, #251): je Stelle eine
 * private Anzeige des Empfängers, zugeordnet wie jede Anzeige (§ 4.4, Firma + Titel), danach für ihn gesichtet.
 *
 * - **Quelle** je Portal (z. B. „linkedin“), **externe ID** `<ID des Empfängers>:<ID der Stelle beim Portal>`: So hat
 *   jeder Jobsuchende seine eigene Anzeige, und dieselbe Stelle in einer späteren Mail an ihn aktualisiert die
 *   bestehende (§ 4.4 Punkt 1; vom PO am 25.12.2026 entschieden). Der Empfänger steht in „hinzugefügt von“.
 * - **Gespeichert** werden nur Titel, Firma, Ort und der gekürzte Link, auch in den Rohdaten. Der Ort ist höchstens
 *   so lang wie `StellenOrt.label` (255 Zeichen); dafür sorgt der Parser des Portals (LinkedinMail::MAX_ORT_ZEICHEN).
 * - **Ort:** in Deutschland geocodiert (Ortssuche, auch eine reine PLZ); nennt die Mail nur „Deutschland“, bleibt er
 *   ohne Koordinaten und gilt als im Umkreis (OrtAusMail). Scheitert das Geocoding technisch, bleibt der Ort vorerst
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
    ) {
    }

    /**
     * @param string               $quelle  Quelle des Portals, z. B. Anzeige::QUELLE_LINKEDIN
     * @param list<AngabenAusMail> $stellen
     *
     * @return array{neu: int, aktualisiert: int}
     */
    public function uebernehmen(Jobsuchender $empfaenger, string $quelle, array $stellen): array
    {
        $empfaengerId = $empfaenger->getId() ?? throw new \LogicException('Der Empfänger ist gespeichert.');
        $zaehler = ['neu' => 0, 'aktualisiert' => 0];
        foreach ($stellen as $angaben) {
            $ergebnis = $this->zuordnung->zuordnen(new NormalisierteAnzeige(
                quelle: $quelle,
                externeId: $empfaengerId.':'.$angaben->externeId,
                firma: $angaben->firma,
                titel: $angaben->titel,
                orte: [$this->ort($angaben->ort)],
                url: $angaben->link,
                rohdaten: [
                    'titel' => $angaben->titel,
                    'firma' => $angaben->firma,
                    'ort' => $angaben->ort,
                    'link' => $angaben->link,
                ],
                hinzugefuegtVon: $empfaenger,
            ));
            ++$zaehler[$ergebnis->istNeueAnzeige() ? 'neu' : 'aktualisiert'];

            $this->sichten->stelleSichtenFuer($empfaenger, $ergebnis->stelle());
        }

        return $zaehler;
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
