<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\StellenOrt;

/**
 * Entfernung (Glossar): Luftlinie vom Wohnort zum nächstgelegenen Ort der Stelle, der Koordinaten hat.
 * Gerechnet wird auf der Kugel (Haversine, mittlerer Erdradius 6371 km) und kaufmännisch auf ganze km
 * gerundet, wie der Umkreis eines Suchprofils.
 *
 * Gemessen wird zu den Orten, die der Jobsuchende sieht (Stelle::fuer()): Orte aus manuellen Anzeigen anderer
 * zählen für ihn nicht (Konzept § 4.5, ADR 0007).
 */
final class Entfernungsmessung
{
    private const float ERDRADIUS_KM = 6371.0;

    public function ortslage(Jobsuchender $jobsuchender, Stelle $stelle): Ortslage
    {
        $wohnortLat = $jobsuchender->getWohnortLat();
        $wohnortLon = $jobsuchender->getWohnortLon();
        $wohnortBekannt = null !== $wohnortLat && null !== $wohnortLon;
        $stelleHatKoordinaten = false;
        $kuerzeste = null;

        foreach ($stelle->fuer($jobsuchender)->getOrte() as $ort) {
            $lat = $ort->getLat();
            $lon = $ort->getLon();
            if (null === $lat || null === $lon) {
                continue;
            }

            $stelleHatKoordinaten = true;
            if (null !== $wohnortLat && null !== $wohnortLon) {
                $km = self::luftlinieKm($wohnortLat, $wohnortLon, $lat, $lon);
                $kuerzeste = null === $kuerzeste ? $km : min($kuerzeste, $km);
            }
        }

        return new Ortslage($wohnortBekannt, $stelleHatKoordinaten, null === $kuerzeste ? null : (int) round($kuerzeste));
    }

    /**
     * Der Ort, der in der Trefferliste neben der Entfernung steht: der nächstgelegene mit Koordinaten, ohne
     * Wohnort oder ohne Koordinaten der erste Ort der Stelle; null, wenn die Stelle keinen Ort hat.
     */
    public function naechsterOrt(Jobsuchender $jobsuchender, Stelle $stelle): ?StellenOrt
    {
        $orte = $stelle->fuer($jobsuchender)->getOrte();
        $wohnortLat = $jobsuchender->getWohnortLat();
        $wohnortLon = $jobsuchender->getWohnortLon();
        $naechster = null;
        $kuerzeste = null;

        if (null !== $wohnortLat && null !== $wohnortLon) {
            foreach ($orte as $ort) {
                $lat = $ort->getLat();
                $lon = $ort->getLon();
                if (null === $lat || null === $lon) {
                    continue;
                }

                $km = self::luftlinieKm($wohnortLat, $wohnortLon, $lat, $lon);
                if (null === $kuerzeste || $km < $kuerzeste) {
                    $kuerzeste = $km;
                    $naechster = $ort;
                }
            }
        }

        return $naechster ?? $orte[0] ?? null;
    }

    /**
     * Alle Orte der Stelle mit ihrer Entfernung für die Detailansicht: nächstgelegener zuerst, Orte ohne
     * Entfernung (kein Wohnort, keine Koordinaten) danach in ihrer Reihenfolge an der Stelle. Gerundet wie die
     * Entfernung der Sichtung, gleich weite Orte behalten ihre Reihenfolge.
     *
     * @return list<OrtMitEntfernung>
     */
    public function orteMitEntfernung(Jobsuchender $jobsuchender, Stelle $stelle): array
    {
        $wohnortLat = $jobsuchender->getWohnortLat();
        $wohnortLon = $jobsuchender->getWohnortLon();
        $mitEntfernung = [];
        $ohneEntfernung = [];

        foreach ($stelle->fuer($jobsuchender)->getOrte() as $ort) {
            $lat = $ort->getLat();
            $lon = $ort->getLon();
            if (null === $wohnortLat || null === $wohnortLon || null === $lat || null === $lon) {
                $ohneEntfernung[] = new OrtMitEntfernung($ort, null);
                continue;
            }

            $mitEntfernung[] = new OrtMitEntfernung($ort, (int) round(self::luftlinieKm($wohnortLat, $wohnortLon, $lat, $lon)));
        }

        usort($mitEntfernung, static fn (OrtMitEntfernung $a, OrtMitEntfernung $b): int => $a->entfernungKm <=> $b->entfernungKm);

        return [...$mitEntfernung, ...$ohneEntfernung];
    }

    private static function luftlinieKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $h = sin(($phi2 - $phi1) / 2) ** 2 + cos($phi1) * cos($phi2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 2 * self::ERDRADIUS_KM * asin(min(1.0, sqrt($h)));
    }
}
