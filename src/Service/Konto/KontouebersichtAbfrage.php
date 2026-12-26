<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Ba\BaAbfragen;
use App\Service\Ba\BaNormalisierung;
use App\Service\Llm\Llm;
use App\Service\Status\LlmVerbrauchsabfrage;

/**
 * Sammelt die Übersicht zum eigenen Konto (Konzept § 4.1, ADR 0007, E4).
 *
 * Eigene Abfragen sind die, die der BA-Lauf aus den aktiven Suchprofilen des Jobsuchenden baut (BaAbfragen). Gleiche
 * Abfragen mehrerer Jobsuchender sind zusammengelegt (§ 4.3): Ihre Läufe gehören allen, die sie stellen, und die
 * Zahlen gelten pro Abfrage. Läufe anderer Abfragen erscheinen nicht. Bisher fragt nur die BA mit Abfragen aus
 * Suchprofilen ab.
 */
final readonly class KontouebersichtAbfrage
{
    public const int ANZAHL_QUELLENLAEUFE = 20;

    public function __construct(
        private Llm $llm,
        private LlmVerbrauchsabfrage $llmVerbrauch,
        private SuchprofilRepository $suchprofile,
        private QuellenLaufRepository $quellenlaeufe,
    ) {
    }

    public function abfragen(Jobsuchender $jobsuchender): Kontouebersicht
    {
        $suchbegriffe = [];
        foreach (BaAbfragen::ausSuchprofilen($this->suchprofile->aktiveVon($jobsuchender)) as $abfrage) {
            $suchbegriffe[$abfrage->schluessel()] = $abfrage->bezeichnung();
        }

        $laeufe = [];
        foreach ($this->quellenlaeufe->letzteDerAbfragen(BaNormalisierung::QUELLE, array_keys($suchbegriffe), self::ANZAHL_QUELLENLAEUFE) as $lauf) {
            $schluessel = $lauf->getAbfrageSchluessel();
            if (null !== $schluessel && isset($suchbegriffe[$schluessel])) {
                $laeufe[] = new EigenerQuellenLauf($lauf, $suchbegriffe[$schluessel]);
            }
        }

        $weg = $this->llm->zustand($jobsuchender, null);
        $anschreibenUeberBetreiber = $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->istUeberFreigabe();

        return new Kontouebersicht(
            $weg->eigenerKey,
            $this->llm->eigenesTageslimit($jobsuchender),
            $this->llm->callsHeute($jobsuchender),
            $this->llmVerbrauch->eines($jobsuchender),
            [] !== $suchbegriffe,
            $laeufe,
            $weg,
            $this->llm->callsUeberAdminHeute($jobsuchender),
            $this->llm->tageslimitAnschreiben($jobsuchender),
            $anschreibenUeberBetreiber ? $this->llm->callsAnschreibenUeberAdminHeute($jobsuchender) : $this->llm->callsAnschreibenHeute($jobsuchender),
            $this->llm->modellAnschreiben(),
            $anschreibenUeberBetreiber,
        );
    }
}
