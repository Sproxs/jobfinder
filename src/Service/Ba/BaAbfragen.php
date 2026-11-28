<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;

/**
 * Baut aus den aktiven Suchprofilen aller Jobsuchenden die BA-Abfragen (Konzept § 4.3).
 *
 * Eine Abfrage pro (Suchprofil, Keyword). `wo` ist der Wohnort des Jobsuchenden aus dem Kandidatenprofil,
 * `umkreis` der des Suchprofils. „Nur remote“ fragt deutschlandweit ab, ohne `wo` und `umkreis`. Ohne
 * gefundenen Wohnort (keiner eingetragen oder nicht geocodiert) fragen alle Suchprofile des Jobsuchenden
 * deutschlandweit ab. Identische Abfragen mehrerer Suchprofile oder Jobsuchender werden zusammengelegt.
 */
final readonly class BaAbfragen
{
    public function __construct(private SuchprofilRepository $suchprofile)
    {
    }

    /**
     * @return list<BaAbfrage>
     */
    public function fuerAktiveSuchprofile(): array
    {
        return self::ausSuchprofilen($this->suchprofile->aktive());
    }

    /**
     * Inaktive Suchprofile werden übersprungen. Die Reihenfolge folgt den Suchprofilen und ihren Keywords;
     * von zusammengelegten Abfragen bleibt die erste.
     *
     * @param iterable<Suchprofil> $suchprofile
     *
     * @return list<BaAbfrage>
     */
    public static function ausSuchprofilen(iterable $suchprofile): array
    {
        $abfragen = [];
        foreach ($suchprofile as $suchprofil) {
            if (!$suchprofil->istAktiv()) {
                continue;
            }
            foreach ($suchprofil->getKeywords() as $keyword) {
                $abfrage = self::abfrage($suchprofil, $keyword);
                if (null !== $abfrage) {
                    $abfragen[$abfrage->schluessel()] ??= $abfrage;
                }
            }
        }

        return array_values($abfragen);
    }

    private static function abfrage(Suchprofil $suchprofil, string $keyword): ?BaAbfrage
    {
        if ('' === trim($keyword)) {
            return null;
        }

        $vermittlerAusschliessen = $suchprofil->istVermittlerAusschliessen();
        if (!$suchprofil->getRemoteModus()->hatUmkreis()) {
            return BaAbfrage::deutschlandweit($keyword, $vermittlerAusschliessen);
        }

        $umkreisKm = $suchprofil->getUmkreisKm();
        if (null === $umkreisKm || $umkreisKm <= 0) {
            // Ohne Umkreis darf nur „nur remote“ abfragen; das Formular lässt so ein Suchprofil gar nicht zu.
            return null;
        }

        $jobsuchender = $suchprofil->getJobsuchender();
        $wohnort = $jobsuchender->getWohnortLabel();
        if (null === $wohnort || '' === trim($wohnort) || !$jobsuchender->istWohnortBekannt()) {
            return BaAbfrage::deutschlandweit($keyword, $vermittlerAusschliessen);
        }

        return new BaAbfrage($keyword, $wohnort, $umkreisKm, $vermittlerAusschliessen);
    }
}
