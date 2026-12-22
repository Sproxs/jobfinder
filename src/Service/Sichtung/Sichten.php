<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\SichtungRepository;
use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Bewertung\BewertungAnstossen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Sichten (Pipeline-Schritt 4, Konzept § 4.5): prüft Stellen gegen die aktiven Suchprofile eines
 * Jobsuchenden und legt pro Jobsuchendem und Stelle genau eine Sichtung an oder berechnet sie neu. Wird eine
 * Sichtung dabei zum Treffer, geht sie zum Bewerten an den Worker, wenn sie noch keine Bewertung hat (Konzept § 3).
 */
final class Sichten
{
    /** So viele Stellen pro Portion; danach wird gespeichert und der EntityManager geleert. */
    private const int PORTION = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SichtungRepository $sichtungRepository,
        private readonly StelleRepository $stelleRepository,
        private readonly SuchprofilRepository $suchprofilRepository,
        private readonly ClockInterface $clock,
        private readonly Suchprofilpruefung $pruefung,
        private readonly BewertungAnstossen $bewertungAnstossen,
    ) {
    }

    /**
     * Neues Sichten für einen Jobsuchenden: alle Stellen, die für ihn noch ausgeschrieben sind, plus alle seine
     * Treffer ab „Interessant“. Stellen, deren aktive Anzeigen alle manuelle Anzeigen anderer sind, gehören für ihn
     * nicht dazu (Konzept § 4.5, B4). Speichert portionsweise und leert dabei den EntityManager; vorher geladene Entitäten
     * sind danach nicht mehr verwaltet.
     *
     * Für ein Konto in der Löschfrist und ein wartendes Konto wird nicht gesichtet (Konzept § 4.5, ADR 0009): Die
     * Bilanz bleibt leer, nichts ändert sich.
     */
    public function alleSichten(Jobsuchender $jobsuchender): Sichtenbilanz
    {
        $jobsuchenderId = $jobsuchender->getId() ?? throw new \LogicException('Nur gespeicherte Jobsuchende können sichten.');
        $bilanz = new Sichtenbilanz();
        if ($jobsuchender->ruht()) {
            return $bilanz;
        }
        $this->portionsweiseSichten($jobsuchenderId, $this->stelleRepository->idsZumNeuenSichten($jobsuchender), $bilanz, $this->clock->now(), false);

        return $bilanz;
    }

    /**
     * Sichten nach dem Zuordnen (Konzept § 3): diese Stellen für alle Jobsuchenden mit mindestens einem aktiven
     * Suchprofil außerhalb der Löschfrist, nach den Regeln beim neuen Sichten. Unbekannte Stellen-IDs werden übersprungen, ebenso Stellen, die
     * für den Jobsuchenden nicht mehr ausgeschrieben sind, etwa weil ihre aktiven Anzeigen alle manuelle Anzeigen
     * anderer sind: Sie bekommen keine neue Sichtung, und eine bestehende bleibt, wie sie ist (§ 4.5, B4). Mehrfach
     * aufgerufen ändert sich nichts mehr: Die Sichtung wird neu berechnet, nicht neu angelegt. Speichert
     * portionsweise und leert dabei den EntityManager.
     *
     * Mit $nurFuerJobsuchenden nur für diesen Jobsuchenden, sofern er zu den genannten gehört (nachträgliche
     * Koordinaten am Ort einer manuellen Anzeige, #245).
     *
     * @param list<int> $stellenIds
     */
    public function stellenSichten(array $stellenIds, ?int $nurFuerJobsuchenden = null): Sichtenbilanz
    {
        $bilanz = new Sichtenbilanz();
        $stellenIds = array_values(array_unique($stellenIds));
        if ([] === $stellenIds) {
            return $bilanz;
        }

        $am = $this->clock->now();
        foreach ($this->suchprofilRepository->jobsuchendeMitAktivemSuchprofil() as $jobsuchenderId) {
            if (null !== $nurFuerJobsuchenden && $nurFuerJobsuchenden !== $jobsuchenderId) {
                continue;
            }
            $this->portionsweiseSichten($jobsuchenderId, $stellenIds, $bilanz, $am, true);
        }

        return $bilanz;
    }

    /**
     * Sichten nach dem Trennen (Konzept § 4.4 Punkt 3), ohne ruhende Konten (Löschfrist, wartend):
     * - die alte Stelle für alle nach den Regeln beim neuen Sichten (§ 3, § 4.5): für die Jobsuchenden mit mindestens
     *   einem aktiven Suchprofil und für alle mit einer Sichtung der Stelle, auch ohne aktives Suchprofil; auch die
     *   Treffer ab „Interessant“ von Jobsuchenden, für die sie nicht mehr ausgeschrieben ist;
     * - die neue Stelle wie eine neu angelegte für alle mit mindestens einem aktiven Suchprofil (Treffer starten bei
     *   „Neu“).
     * Mehrfach aufgerufen ändert sich nichts mehr.
     */
    public function nachTrennenSichten(int $alteStelleId, int $neueStelleId): Sichtenbilanz
    {
        $bilanz = new Sichtenbilanz();
        $am = $this->clock->now();
        $mitSuchprofil = $this->suchprofilRepository->jobsuchendeMitAktivemSuchprofil();
        $alle = array_values(array_unique([...$mitSuchprofil, ...$this->sichtungRepository->jobsuchendeMitSichtungZu($alteStelleId)]));
        sort($alle);
        foreach ($alle as $jobsuchenderId) {
            $this->portionsweiseSichten($jobsuchenderId, [$alteStelleId], $bilanz, $am, true, true);
        }
        foreach ($mitSuchprofil as $jobsuchenderId) {
            $this->portionsweiseSichten($jobsuchenderId, [$neueStelleId], $bilanz, $am, true);
        }

        return $bilanz;
    }

    /**
     * Eine Stelle für einen Jobsuchenden sichten, auch ohne aktives Suchprofil, nach den Regeln beim neuen Sichten;
     * die Sichtung wird angelegt oder neu berechnet und gespeichert. Anders als die übrigen Methoden leert sie den
     * EntityManager nicht. Für eine Stelle, die der Jobsuchende selbst hinzufügt (Konzept § 4.3 „Manuell“); ob sie
     * für ihn ausgeschrieben ist, prüft die Methode nicht.
     */
    public function stelleSichtenFuer(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $stelleId = $stelle->getId() ?? throw new \LogicException('Nur gespeicherte Stellen können gesichtet werden.');
        $am = $this->clock->now();

        $sichtung = $this->sichtungRepository->vonJobsuchendemZuStellen($jobsuchender, [$stelleId])[$stelleId] ?? null;
        if (null === $sichtung) {
            $sichtung = new Sichtung($jobsuchender, $stelle, $am);
            $this->entityManager->persist($sichtung);
        }
        $ergebnis = $this->pruefung->sichtungsergebnis($jobsuchender, $this->suchprofilRepository->aktiveVon($jobsuchender), $stelle);
        $aenderung = $sichtung->ergebnisUebernehmen($ergebnis, $am);
        $this->entityManager->flush();

        if (Sichtungsaenderung::NeuerTreffer === $aenderung) {
            $this->bewertungAnstossen->fuerNeueTreffer([$sichtung]);
        }

        return $sichtung;
    }

    /**
     * @param list<int> $stellenIds
     * @param bool      $nurAusgeschriebene   Stellen überspringen, die für den Jobsuchenden nicht mehr ausgeschrieben sind
     * @param bool      $trefferAbInteressant mit $nurAusgeschriebene: seine Treffer ab „Interessant“ trotzdem neu berechnen
     */
    private function portionsweiseSichten(int $jobsuchenderId, array $stellenIds, Sichtenbilanz $bilanz, \DateTimeImmutable $am, bool $nurAusgeschriebene, bool $trefferAbInteressant = false): void
    {
        foreach (array_chunk($stellenIds, self::PORTION) as $portion) {
            $jobsuchender = $this->entityManager->find(Jobsuchender::class, $jobsuchenderId)
                ?? throw new \RuntimeException(\sprintf('Jobsuchender %d gibt es nicht mehr.', $jobsuchenderId));
            $suchprofile = $this->suchprofilRepository->aktiveVon($jobsuchender);
            $vorhandene = $this->sichtungRepository->vonJobsuchendemZuStellen($jobsuchender, $portion);

            $stellen = $this->stelleRepository->mitOrtenUndAnzeigen($portion);
            $neueTreffer = [];
            foreach ($stellen as $stelle) {
                $sichtung = $vorhandene[(int) $stelle->getId()] ?? null;
                if ($nurAusgeschriebene && !$stelle->fuer($jobsuchender)->istAusgeschrieben()
                    && !($trefferAbInteressant && null !== $sichtung && $sichtung->istTreffer() && Bewerbungsstand::Neu !== $sichtung->getBewerbungsstand())) {
                    continue;
                }

                if (null === $sichtung) {
                    $sichtung = new Sichtung($jobsuchender, $stelle, $am);
                    $this->entityManager->persist($sichtung);
                }
                $aenderung = $sichtung->ergebnisUebernehmen($this->pruefung->sichtungsergebnis($jobsuchender, $suchprofile, $stelle), $am);
                $bilanz->zaehlen($aenderung);
                if (Sichtungsaenderung::NeuerTreffer === $aenderung) {
                    $neueTreffer[] = $sichtung;
                }
            }

            $this->entityManager->flush();
            // Erst nach dem Speichern: Neue Sichtungen haben dann eine ID, und der Worker findet sie.
            $this->bewertungAnstossen->fuerNeueTreffer($neueTreffer);
            $this->entityManager->clear();
        }
    }
}
