<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Repository\SichtungRepository;
use App\Service\Sichtung\Entfernungsmessung;

/**
 * Trefferliste (Konzept § 4.7 Punkt 1): die Treffer eines Jobsuchenden nach Filtern, neueste zuerst,
 * seitenweise.
 */
final class Trefferliste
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
    public function seite(Jobsuchender $jobsuchender, Trefferfilter $filter, int $seite): Trefferseite
    {
        $seite = max(1, $seite);
        [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        $seiten = max(1, (int) ceil($gesamt / self::PRO_SEITE));

        if ($seite > $seiten) {
            $seite = $seiten;
            [$treffer, $gesamt] = $this->sichtungen->trefferliste($jobsuchender, $filter, self::PRO_SEITE, ($seite - 1) * self::PRO_SEITE);
        }

        $zeilen = [];
        foreach ($treffer as $sichtung) {
            $stelle = $sichtung->getStelle();
            $naechsterOrt = $this->entfernungsmessung->naechsterOrt($jobsuchender, $stelle);
            $zeilen[] = new Trefferzeile(
                $sichtung,
                $naechsterOrt,
                max(0, \count($stelle->getOrte()) - 1),
                self::eineAnzeigeProQuelle($stelle->getAnzeigen()),
            );
        }

        return new Trefferseite($zeilen, $gesamt, $seite, $seiten);
    }

    /**
     * Pro Quelle die zuletzt gesehene aktive Anzeige mit Link, in der Reihenfolge, in der die Quellen zur
     * Stelle kamen.
     *
     * @param list<Anzeige> $anzeigen
     *
     * @return list<Anzeige>
     */
    private static function eineAnzeigeProQuelle(array $anzeigen): array
    {
        $proQuelle = [];
        foreach ($anzeigen as $anzeige) {
            if (!$anzeige->istAktiv() || null === $anzeige->getUrl()) {
                continue;
            }

            $bisher = $proQuelle[$anzeige->getQuelle()] ?? null;
            if (null === $bisher || $anzeige->getZuletztGesehen() > $bisher->getZuletztGesehen()) {
                $proQuelle[$anzeige->getQuelle()] = $anzeige;
            }
        }

        return array_values($proQuelle);
    }
}
