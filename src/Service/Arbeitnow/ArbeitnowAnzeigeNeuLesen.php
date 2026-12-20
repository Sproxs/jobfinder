<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Anzeige;
use App\Service\Geocoding\Geocoder;
use App\Service\Zuordnung\AnzeigeNeuLesen;
use App\Service\Zuordnung\NormalisierteAnzeige;

/**
 * Liest eine gespeicherte Arbeitnow-Anzeige aus ihrem Eintrag im Feed (`rohdaten.eintrag`) so, wie der Lauf sie beim
 * Einsammeln liest: ArbeitnowNormalisierung, dann die Orte weltweit geocodiert (ArbeitnowOrte). Ohne Koordinaten gälte
 * ein Ort wie London als im Umkreis (ADR 0003); scheitert das Geocoding technisch und ist die Anzeige nicht remote,
 * liest er deshalb nichts, wie der Lauf sie zurückstellt.
 */
final readonly class ArbeitnowAnzeigeNeuLesen implements AnzeigeNeuLesen
{
    public function __construct(
        private ArbeitnowNormalisierung $normalisierung,
        private Geocoder $geocoder,
    ) {
    }

    public function quelle(): string
    {
        return ArbeitnowNormalisierung::QUELLE;
    }

    public function neuLesen(Anzeige $anzeige): ?NormalisierteAnzeige
    {
        $eintrag = $anzeige->getRohdaten()['eintrag'] ?? null;
        if (!\is_array($eintrag)) {
            return null;
        }

        try {
            $gelesen = $this->normalisierung->normalisieren($eintrag);
        } catch (UnbrauchbareArbeitnowAnzeige) {
            return null;
        }

        return ArbeitnowOrte::geocodiert($this->geocoder, $gelesen);
    }
}
