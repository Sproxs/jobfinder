<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Arbeitsmodell;
use App\Entity\RemoteModus;

/**
 * Ortskriterium nach Remote-Modus (Konzept § 4.5, ADR 0003):
 *
 * | Remote-Modus         | im Umkreis            | außerhalb des Umkreises           |
 * |----------------------|-----------------------|-----------------------------------|
 * | egal                 | alles                 | nur „remote“                      |
 * | remote oder hybrid   | alles außer „vor Ort“ | nur „remote“                      |
 * | nur remote           | – (kein Umkreis)      | „remote“ und „Homeoffice möglich“ |
 *
 * Ohne Wohnort mit Koordinaten entfällt das Kriterium bei „egal“ und „remote oder hybrid“; „nur remote“
 * gilt weiter. Hat kein Ort der Stelle Koordinaten, gilt sie als im Umkreis. Die Grenze gehört zum Umkreis.
 */
final class Ortsregel
{
    /**
     * Der Filtergrund, an dem die Stelle scheitert; null = bestanden.
     *
     * @param int|null $umkreisKm Umkreis des Suchprofils; fehlt er bei einem Modus mit Umkreis, zählt er als 0 km
     */
    public function grund(RemoteModus $modus, ?int $umkreisKm, Arbeitsmodell $arbeitsmodell, Ortslage $lage): ?string
    {
        if (!$modus->hatUmkreis()) {
            return $this->nurRemote($arbeitsmodell, $lage);
        }

        if (!$lage->wohnortBekannt) {
            return null;
        }

        $umkreis = $umkreisKm ?? 0;
        $entfernung = $lage->entfernungKm;

        if (null === $entfernung || $entfernung <= $umkreis) {
            if (RemoteModus::RemoteOderHybrid === $modus && Arbeitsmodell::VorOrt === $arbeitsmodell) {
                return null === $entfernung
                    ? \sprintf('Arbeitsmodell vor Ort, Ort ohne Koordinaten (gilt als im Umkreis %s km)', self::km($umkreis))
                    : \sprintf('Arbeitsmodell vor Ort, %s km entfernt (Umkreis %s km)', self::km($entfernung), self::km($umkreis));
            }

            return null;
        }

        if (Arbeitsmodell::Remote === $arbeitsmodell) {
            return null;
        }

        return \sprintf('%s km entfernt (Umkreis %s km), Arbeitsmodell %s', self::km($entfernung), self::km($umkreis), $arbeitsmodell->bezeichnung());
    }

    /**
     * „nur remote“ hat keinen Umkreis: Egal wie weit, nur „remote“ und „Homeoffice möglich“ kommen durch.
     */
    private function nurRemote(Arbeitsmodell $arbeitsmodell, Ortslage $lage): ?string
    {
        if (Arbeitsmodell::Remote === $arbeitsmodell || Arbeitsmodell::HomeofficeMoeglich === $arbeitsmodell) {
            return null;
        }

        $grund = \sprintf('Arbeitsmodell %s (nur remote)', $arbeitsmodell->bezeichnung());

        if (null !== $lage->entfernungKm) {
            return \sprintf('%s, %s km entfernt', $grund, self::km($lage->entfernungKm));
        }

        return $lage->istOrtOhneKoordinaten() ? $grund.', Ort ohne Koordinaten' : $grund;
    }

    private static function km(int $km): string
    {
        return number_format($km, 0, ',', '.');
    }
}
