<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Geocoding\Ortssuche;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;

/**
 * Orte einer BA-Anzeige, die die BA ohne Koordinaten liefert, in Deutschland geocodieren (Konzept § 4.3, § 4.5;
 * ADR 0003; #245, vom PO am 21.12.2026 entschieden). Gesucht wird nach der Reihenfolge aus Ortssuche („PLZ Ort“,
 * PLZ, Ortsname). Orte mit Koordinaten der BA werden nicht angefragt.
 *
 * Ohne Treffer oder bei einem technischen Fehler bleibt der Ort ohne Koordinaten und gilt als im Umkreis; die Anzeige
 * wird trotzdem übernommen. Anders als bei Arbeitnow wird nichts zurückgestellt, weil ein BA-Lauf nur neue Anzeigen
 * holt und eine zurückgestellte verloren ginge. Einen technisch gescheiterten Ort versucht der tägliche Nachhol-Job
 * erneut (Ortsnachholung).
 */
final readonly class BaOrte
{
    public function __construct(private Ortssuche $ortssuche)
    {
    }

    public function geocodiert(NormalisierteAnzeige $anzeige): NormalisierteAnzeige
    {
        $orte = [];
        $geaendert = false;
        foreach ($anzeige->orte as $ort) {
            if (null !== $ort->lat && null !== $ort->lon) {
                $orte[] = $ort;
                continue;
            }
            $geocodierung = $this->ortssuche->suchen($ort->label, $ort->plz);
            if (!$geocodierung->istBekannt()) {
                $orte[] = $ort;
                continue;
            }
            $orte[] = new NormalisierterOrt($ort->label, $ort->plz, $geocodierung->lat, $geocodierung->lon);
            $geaendert = true;
        }

        return $geaendert ? $anzeige->mitOrten($orte) : $anzeige;
    }
}
