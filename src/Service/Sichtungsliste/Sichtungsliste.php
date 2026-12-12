<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

use App\Entity\Jobsuchender;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Entfernungsmessung;

/**
 * Sichtungen (Konzept § 4.7 Punkt 3): die gescheiterten Sichtungen noch ausgeschriebener Stellen eines
 * Jobsuchenden nach Filtern, neueste Stellen zuerst, seitenweise.
 */
final class Sichtungsliste
{
    public const int PRO_SEITE = 50;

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
        $seite = max(1, $seite);
        [$gescheitert, $gesamt] = $this->sichtungen->gescheiterte($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        if ($seite > $seiten) {
            $seite = $seiten;
            [$gescheitert, $gesamt] = $this->sichtungen->gescheiterte($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        }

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
