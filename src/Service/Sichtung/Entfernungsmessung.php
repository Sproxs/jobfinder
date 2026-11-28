<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;

/**
 * Entfernung (Glossar): Luftlinie vom Wohnort zum nächstgelegenen Ort der Stelle, der Koordinaten hat.
 * Gerechnet wird auf der Kugel (Haversine, mittlerer Erdradius 6371 km) und kaufmännisch auf ganze km
 * gerundet, wie der Umkreis eines Suchprofils.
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

        foreach ($stelle->getOrte() as $ort) {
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

    private static function luftlinieKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $h = sin(($phi2 - $phi1) / 2) ** 2 + cos($phi1) * cos($phi2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 2 * self::ERDRADIUS_KM * asin(min(1.0, sqrt($h)));
    }
}
