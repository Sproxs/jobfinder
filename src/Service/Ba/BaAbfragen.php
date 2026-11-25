<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;

/**
 * Baut aus den aktiven Suchprofilen aller Jobsuchenden die BA-Abfragen (Konzept § 4.3).
 *
 * Eine Abfrage pro (Suchprofil, Keyword). „Nur remote“ fragt deutschlandweit ab, auch wenn das Suchprofil
 * einen Ort hat; alle anderen Remote-Modi fragen nur mit Ort und Umkreis ab. Identische Abfragen
 * mehrerer Suchprofile oder Jobsuchender werden zusammengelegt.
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

        if (RemoteModus::NurRemote === $suchprofil->getRemoteModus()) {
            return BaAbfrage::deutschlandweit($keyword, $suchprofil->istVermittlerAusschliessen());
        }

        $ort = $suchprofil->getOrtLabel();
        $umkreisKm = $suchprofil->getUmkreisKm();
        if (null === $ort || null === $umkreisKm || $umkreisKm <= 0) {
            // Ohne Ort darf nur „nur remote“ abfragen; das Formular lässt so ein Suchprofil gar nicht zu.
            return null;
        }

        return new BaAbfrage($keyword, $ort, $umkreisKm, $suchprofil->istVermittlerAusschliessen());
    }
}
