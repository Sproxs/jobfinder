<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\Suchprofil;

/**
 * Prüft eine Stelle gegen die harten Kriterien eines Suchprofils (Konzept § 4.5), ohne LLM (ADR 0002).
 * Geprüft werden Ort (Ortskriterium nach Remote-Modus), Keywords und Ausschluss-Keywords, Mindestgehalt,
 * Vermittlerstellen (nur wenn das Suchprofil sie ausschließt) sowie ausgeschlossene Firmen und Branchen.
 * Die Filtergründe stehen in dieser Reihenfolge, wie in der Tabelle in § 4.5.
 */
final class Suchprofilpruefung
{
    private readonly Keywordregel $keywordregel;
    private readonly Entfernungsmessung $entfernungsmessung;
    private readonly Ortsregel $ortsregel;
    private readonly Gehaltsregel $gehaltsregel;
    private readonly Ausschlusslisten $ausschlusslisten;

    public function __construct(
        private readonly Vermittlerregel $vermittlerregel,
    ) {
        $this->keywordregel = new Keywordregel();
        $this->entfernungsmessung = new Entfernungsmessung();
        $this->ortsregel = new Ortsregel();
        $this->gehaltsregel = new Gehaltsregel();
        $this->ausschlusslisten = new Ausschlusslisten();
    }

    /**
     * Prüft die Stelle gegen alle übergebenen (aktiven, gespeicherten) Suchprofile eines Jobsuchenden.
     * Treffer heißt: mindestens eines bestanden. Die Entfernung vom Wohnort gehört zur Sichtung, nicht zum
     * Suchprofil, und wird deshalb auch ohne aktives Suchprofil gemessen.
     *
     * @param list<Suchprofil> $suchprofile
     */
    public function sichtungsergebnis(Jobsuchender $jobsuchender, array $suchprofile, Stelle $stelle): Sichtungsergebnis
    {
        $lage = $this->entfernungsmessung->ortslage($jobsuchender, $stelle);
        $bestanden = [];
        $filtergruende = [];

        foreach ($suchprofile as $suchprofil) {
            $id = $suchprofil->getId() ?? throw new \LogicException('Nur gespeicherte Suchprofile können gesichtet werden.');
            $gruende = $this->gruendeBei($suchprofil, $stelle, $lage);

            if ([] === $gruende) {
                $bestanden[] = $id;
            } else {
                $filtergruende[] = ['suchprofil_id' => $id, 'suchprofil' => $suchprofil->getName(), 'gruende' => $gruende];
            }
        }

        return new Sichtungsergebnis($bestanden, $filtergruende, $lage->entfernungKm);
    }

    /**
     * Die Filtergründe, an denen die Stelle scheitert; leer = bestanden. Gemessen wird vom Wohnort des
     * Jobsuchenden, dem das Suchprofil gehört.
     *
     * @return list<string>
     */
    public function gruende(Suchprofil $suchprofil, Stelle $stelle): array
    {
        return $this->gruendeBei($suchprofil, $stelle, $this->entfernungsmessung->ortslage($suchprofil->getJobsuchender(), $stelle));
    }

    /**
     * @return list<string>
     */
    private function gruendeBei(Suchprofil $suchprofil, Stelle $stelle, Ortslage $lage): array
    {
        $gruende = [];

        $ortsgrund = $this->ortsregel->grund($suchprofil->getRemoteModus(), $suchprofil->getUmkreisKm(), $stelle->getArbeitsmodell(), $lage);
        if (null !== $ortsgrund) {
            $gruende[] = $ortsgrund;
        }

        if (null === $this->keywordregel->erstesTreffendes($suchprofil->getKeywords(), $stelle->getTitel(), $stelle->getBeschreibung())) {
            $gruende[] = 'Kein Keyword in Titel oder Beschreibung';
        }

        foreach ($this->keywordregel->treffende($suchprofil->getAusschlussKeywords(), $stelle->getTitel()) as $ausschluss) {
            $gruende[] = \sprintf('Ausschluss-Keyword „%s“ im Titel', $ausschluss);
        }

        $weitere = [
            $this->gehaltsregel->grund($suchprofil->getMindestgehalt(), $stelle),
            $suchprofil->istVermittlerAusschliessen() ? $this->vermittlerregel->grund($stelle) : null,
            $this->ausschlusslisten->firmengrund($suchprofil->getAusgeschlosseneFirmen(), $stelle),
            $this->ausschlusslisten->branchengrund($suchprofil->getAusgeschlosseneBranchen(), $stelle),
        ];

        return [...$gruende, ...array_values(array_filter($weitere, static fn (?string $grund): bool => null !== $grund))];
    }
}
