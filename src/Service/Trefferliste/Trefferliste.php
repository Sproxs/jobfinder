<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Entfernungsmessung;
use App\Service\Sichtungsliste\Sichtungsfilter;

/**
 * Trefferliste (Konzept § 4.7 Punkt 1): die Treffer eines Jobsuchenden nach Filtern und Sortierung, seitenweise,
 * jeder mit seiner aktuellen Bewertung.
 */
final class Trefferliste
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
        private readonly BewertungRepository $bewertungen,
        private readonly KandidatenprofilRepository $kandidatenprofile,
    ) {
    }

    /**
     * Für den Hinweis „Kandidatenprofil seit X Bewertungen geändert“ (Konzept § 4.6, F5): wie viele offene Treffer
     * (Neu, Gemerkt) eine aktuelle Bewertung von vor der letzten Änderung an Lebenslauf oder Prioritäten haben.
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
        $seite = min(max(1, $seite), self::HOECHSTE_SEITE);
        [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        if ($seite > $seiten) {
            $seite = $seiten;
            [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        }

        return $this->zeilen($jobsuchender, $treffer, $gesamt, $seite, $seiten);
    }

    /**
     * „Weitere laden“ im neuen Design (#347): die ersten $seite Seiten auf einmal, damit ein normaler Link ohne
     * JavaScript die Liste verlängert. Eine Seite über die letzte hinaus ergibt alle Treffer.
     */
    public function bisSeite(Jobsuchender $jobsuchender, Trefferfilter $filter, int $seite): Trefferseite
    {
        $seite = min(max(1, $seite), self::HOECHSTE_SEITE);
        [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, $seite * self::PRO_SEITE, 0);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        return $this->zeilen($jobsuchender, $treffer, $gesamt, min($seite, $seiten), $seiten);
    }

    /**
     * Zahl der Treffer nach den Filtern je Gruppe nach Passung (#347), über alle Seiten.
     *
     * @return array<value-of<Passungsgruppe>, int>
     */
    public function jeGruppe(Jobsuchender $jobsuchender, Trefferfilter $filter): array
    {
        return $this->sichtungen->trefferJeGruppe($jobsuchender, $filter);
    }

    /**
     * Zähler der Reiter auf der Seite „Stellen“ (#347): Treffer bei „Neu“ und bei „Gemerkt“, jeweils ohne Filter
     * und Suche, also auch ohne „nicht mehr ausgeschriebene einblenden“, damit jeder Reiter auf jeder Seite dieselbe
     * Zahl zeigt; „Aussortiert“ zählt die verworfenen Treffer und die gescheiterten Sichtungen noch ausgeschriebener
     * Stellen, ebenfalls ohne Filter.
     *
     * @return array{neu: int, gemerkt: int, aussortiert: int}
     */
    public function reiterZahlen(Jobsuchender $jobsuchender): array
    {
        $filter = new Trefferfilter();
        [, $gescheitert] = $this->sichtungen->gescheiterte($jobsuchender, new Sichtungsfilter(), 0, 0);

        return [
            'neu' => $this->sichtungen->trefferAnzahl($jobsuchender, $filter->mitStand(Bewerbungsstand::Neu)),
            'gemerkt' => $this->sichtungen->trefferAnzahl($jobsuchender, $filter->mitStand(Bewerbungsstand::Interessant)),
            'aussortiert' => $this->sichtungen->trefferAnzahl($jobsuchender, $filter->mitStand(Bewerbungsstand::Verworfen)) + $gescheitert,
        ];
    }

    /**
     * @param list<Sichtung> $treffer
     */
    private function zeilen(Jobsuchender $jobsuchender, array $treffer, int $gesamt, int $seite, int $seiten): Trefferseite
    {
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
