<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Arbeitsmodell;
use App\Service\Geocoding\Geocoder;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;

/**
 * Orte einer Arbeitnow-Anzeige weltweit geocodieren (Konzept § 4.3, § 4.5; ADR 0003, vom PO am 19.12.2026 entschieden).
 */
final class ArbeitnowOrte
{
    /**
     * Die Orte der Anzeige mit Koordinaten, weltweit gesucht (Konzept § 4.3); ohne Treffer bleibt ein Ort ohne
     * Koordinaten. Null, wenn die Anzeige zurückgestellt wird: nicht remote und das Geocoding eines Orts ist technisch
     * gescheitert.
     *
     * Der Lauf geocodiert so beim Einsammeln, ArbeitnowAnzeigeNeuLesen beim Trennen; dieselben Anfragen treffen dabei
     * denselben Eintrag im Ortscache.
     */
    public static function geocodiert(Geocoder $geocoder, NormalisierteAnzeige $anzeige): ?NormalisierteAnzeige
    {
        if ([] === $anzeige->orte) {
            return $anzeige;
        }

        $orte = [];
        foreach ($anzeige->orte as $ort) {
            $geocodierung = $geocoder->geocode($ort->label, weltweit: true);
            if ($geocodierung->istFehler && Arbeitsmodell::Remote !== $anzeige->arbeitsmodell) {
                return null;
            }
            $orte[] = new NormalisierterOrt($ort->label, $ort->plz, $geocodierung->lat, $geocodierung->lon);
        }

        return new NormalisierteAnzeige(
            quelle: $anzeige->quelle,
            externeId: $anzeige->externeId,
            firma: $anzeige->firma,
            titel: $anzeige->titel,
            orte: $orte,
            url: $anzeige->url,
            rohdaten: $anzeige->rohdaten,
            veroeffentlichtAm: $anzeige->veroeffentlichtAm,
            beschreibung: $anzeige->beschreibung,
            branche: $anzeige->branche,
            arbeitsmodell: $anzeige->arbeitsmodell,
            gehaltMin: $anzeige->gehaltMin,
            gehaltMax: $anzeige->gehaltMax,
            gehaltHochgerechnet: $anzeige->gehaltHochgerechnet,
            istVermittlerstelle: $anzeige->istVermittlerstelle,
            hinzugefuegtVon: $anzeige->hinzugefuegtVon,
        );
    }
}
