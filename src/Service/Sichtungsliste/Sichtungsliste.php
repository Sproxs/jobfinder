<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Entfernungsmessung;

/**
 * Sichtungen (Konzept § 4.7 Punkt 3): die gescheiterten Sichtungen noch ausgeschriebener Stellen eines
 * Jobsuchenden nach Filtern, neueste Stellen zuerst, seitenweise.
 */
final class Sichtungsliste
{
    public const int PRO_SEITE = 50;

    /**
     * Höchste Seite, die eine Adresse verlangen kann (#347): Darüber würde `seite * PRO_SEITE` zur Kommazahl. Mehr
     * als 1000 Seiten (50 000 Stellen) zeigt die Liste nicht auf einmal.
     */
    public const int HOECHSTE_SEITE = 1000;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Entfernungsmessung $entfernungsmessung,
    ) {
    }

    /**
     * Eine Seite über die letzte hinaus ergibt die letzte Seite.
     */
    public function seite(Jobsuchender $jobsuchender, Sichtungsfilter $filter, int $seite): Sichtungsseite
    {
        $seite = min(max(1, $seite), self::HOECHSTE_SEITE);
        [$gescheitert, $gesamt] = $this->sichtungen->gescheiterte($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        if ($seite > $seiten) {
            $seite = $seiten;
            [$gescheitert, $gesamt] = $this->sichtungen->gescheiterte($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        }

        return $this->zeilen($jobsuchender, $gescheitert, $gesamt, $seite, $seiten);
    }

    /**
     * „Weitere laden“ im neuen Design (#347): die ersten $seite Seiten auf einmal.
     */
    public function bisSeite(Jobsuchender $jobsuchender, Sichtungsfilter $filter, int $seite): Sichtungsseite
    {
        $seite = min(max(1, $seite), self::HOECHSTE_SEITE);
        [$gescheitert, $gesamt] = $this->sichtungen->gescheiterte($jobsuchender, $filter, $seite * self::PRO_SEITE, 0);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        return $this->zeilen($jobsuchender, $gescheitert, $gesamt, min($seite, $seiten), $seiten);
    }

    /**
     * @param list<Sichtung> $gescheitert
     */
    private function zeilen(Jobsuchender $jobsuchender, array $gescheitert, int $gesamt, int $seite, int $seiten): Sichtungsseite
    {
        $zeilen = [];
        foreach ($gescheitert as $sichtung) {
            $stelle = $sichtung->getStelle();
            $ansicht = $sichtung->getStellenansicht();
            $zeilen[] = new Sichtungszeile(
                $sichtung,
                $this->entfernungsmessung->naechsterOrt($jobsuchender, $stelle),
                max(0, \count($ansicht->getOrte()) - 1),
                $ansicht->anzeigenZumVerlinken(),
            );
        }

        return new Sichtungsseite($zeilen, $gesamt, $seite, $seiten);
    }
}
