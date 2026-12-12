<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Entfernungsmessung;

/**
 * Trefferliste (Konzept § 4.7 Punkt 1): die Treffer eines Jobsuchenden nach Filtern und Sortierung, seitenweise,
 * jeder mit seiner aktuellen Bewertung.
 */
final class Trefferliste
{
    public const int PRO_SEITE = 50;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Entfernungsmessung $entfernungsmessung,
        private readonly BewertungRepository $bewertungen,
        private readonly KandidatenprofilRepository $kandidatenprofile,
    ) {
    }

    /**
     * Für den Hinweis „Kandidatenprofil seit X Bewertungen geändert“ (Konzept § 4.6, F5): wie viele offene Treffer
     * (Neu, Interessant) eine aktuelle Bewertung von vor der letzten Änderung an Lebenslauf oder Prioritäten haben.
     * 0 ohne Kandidatenprofil.
     */
    public function veralteteBewertungen(Jobsuchender $jobsuchender): int
    {
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil) {
            return 0;
        }

        return $this->bewertungen->offeneAelterAls($jobsuchender, $profil->getGeaendertAm());
    }

    /**
     * Eine Seite über die letzte hinaus ergibt die letzte Seite.
     */
    public function seite(Jobsuchender $jobsuchender, Trefferfilter $filter, int $seite): Trefferseite
    {
        $seite = max(1, $seite);
        [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        if ($seite > $seiten) {
            $seite = $seiten;
            [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        }

        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $treffer));

        $zeilen = [];
        foreach ($treffer as $sichtung) {
            $stelle = $sichtung->getStelle();
            $ansicht = $sichtung->getStellenansicht();
            $naechsterOrt = $this->entfernungsmessung->naechsterOrt($jobsuchender, $stelle);
            $zeilen[] = new Trefferzeile(
                $sichtung,
                $naechsterOrt,
                max(0, \count($ansicht->getOrte()) - 1),
                $ansicht->anzeigenZumVerlinken(),
                $bewertungen[(int) $sichtung->getId()] ?? null,
            );
        }

        return new Trefferseite($zeilen, $gesamt, $seite, $seiten);
    }
}
