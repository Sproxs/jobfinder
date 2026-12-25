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
 *
 * Geprüft wird die Stelle, wie der Jobsuchende des Suchprofils sie sieht (Stelle::fuer()): Angaben aus privaten
 * Anzeigen anderer zählen für ihn nicht, die aus seinen eigenen schon (§ 4.5, ADR 0007). Hat er an der Stelle eine
 * aktive Anzeige aus einer Mail, gilt das Keyword-Kriterium als erfüllt; alle anderen Kriterien wirken weiter
 * (Keyword-Ausnahme, § 4.5; Mindestgehalt und Vermittlerstelle vom PO am 25.12.2026 entschieden, #251).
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
        $lage = $this->ortslage($jobsuchender, $stelle);
        $bestanden = [];
        $filtergruende = [];

        foreach ($suchprofile as $suchprofil) {
            $id = $suchprofil->getId() ?? throw new \LogicException('Nur gespeicherte Suchprofile können gesichtet werden.');
            $gruende = self::texte($this->gescheiterteKriterien($suchprofil, $stelle, $lage));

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
        return self::texte($this->gescheiterteKriterien($suchprofil, $stelle, $this->ortslage($suchprofil->getJobsuchender(), $stelle)));
    }

    /**
     * Wo die Stelle vom Wohnort des Jobsuchenden aus liegt (Entfernung, Koordinaten).
     */
    public function ortslage(Jobsuchender $jobsuchender, Stelle $stelle): Ortslage
    {
        return $this->entfernungsmessung->ortslage($jobsuchender, $stelle);
    }

    /**
     * Die Kriterien, an denen die Stelle scheitert, jeweils mit Filtergrund; leer = bestanden. Ein Kriterium
     * kann mehrfach vorkommen (ein Grund pro treffendem Ausschluss-Keyword). Das Suchprofil muss nicht
     * gespeichert sein (Testlauf).
     *
     * @param Ortslage $lage die Ortslage der Stelle vom Wohnort des Jobsuchenden aus, siehe ortslage()
     *
     * @return list<GescheitertesKriterium>
     */
    public function gescheiterteKriterien(Suchprofil $suchprofil, Stelle $stelle, Ortslage $lage): array
    {
        $stelle = $stelle->fuer($suchprofil->getJobsuchender());
        $gruende = [[Kriterium::Ort, $this->ortsregel->grund($suchprofil->getRemoteModus(), $suchprofil->getUmkreisKm(), $stelle->getArbeitsmodell(), $lage)]];

        // Keyword-Ausnahme: Eine eigene aktive Anzeige aus einer Mail ersetzt den Keyword-Treffer (§ 4.5).
        if (!$stelle->hatKeywordAusnahme() && null === $this->keywordregel->erstesTreffendes($suchprofil->getKeywords(), $stelle->getTitel(), $stelle->getBeschreibung())) {
            $gruende[] = [Kriterium::Keywords, 'Kein Keyword in Titel oder Beschreibung'];
        }

        foreach ($this->keywordregel->treffende($suchprofil->getAusschlussKeywords(), $stelle->getTitel()) as $ausschluss) {
            $gruende[] = [Kriterium::AusschlussKeywords, \sprintf('Ausschluss-Keyword „%s“ im Titel', $ausschluss)];
        }

        $gruende[] = [Kriterium::Gehalt, $this->gehaltsregel->grund($suchprofil->getMindestgehalt(), $stelle)];
        $gruende[] = [Kriterium::Vermittlerstelle, $suchprofil->istVermittlerAusschliessen() ? $this->vermittlerregel->grund($stelle) : null];
        $gruende[] = [Kriterium::Firma, $this->ausschlusslisten->firmengrund($suchprofil->getAusgeschlosseneFirmen(), $stelle)];
        $gruende[] = [Kriterium::Branche, $this->ausschlusslisten->branchengrund($suchprofil->getAusgeschlosseneBranchen(), $stelle)];

        $gescheitert = [];
        foreach ($gruende as [$kriterium, $grund]) {
            if (null !== $grund) {
                $gescheitert[] = new GescheitertesKriterium($kriterium, $grund);
            }
        }

        return $gescheitert;
    }

    /**
     * @param list<GescheitertesKriterium> $gescheitert
     *
     * @return list<string>
     */
    public static function texte(array $gescheitert): array
    {
        return array_map(static fn (GescheitertesKriterium $kriterium): string => $kriterium->grund, $gescheitert);
    }
}
