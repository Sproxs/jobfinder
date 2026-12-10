<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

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
     * Neues Sichten für einen Jobsuchenden: alle noch ausgeschriebenen Stellen plus alle seine Treffer ab
     * „Interessant“. Speichert portionsweise und leert dabei den EntityManager; vorher geladene Entitäten
     * sind danach nicht mehr verwaltet.
     */
    public function alleSichten(Jobsuchender $jobsuchender): Sichtenbilanz
    {
        $jobsuchenderId = $jobsuchender->getId() ?? throw new \LogicException('Nur gespeicherte Jobsuchende können sichten.');
        $bilanz = new Sichtenbilanz();
        $this->portionsweiseSichten($jobsuchenderId, $this->stelleRepository->idsZumNeuenSichten($jobsuchender), $bilanz, $this->clock->now());

        return $bilanz;
    }

    /**
     * Sichten nach dem Zuordnen (Konzept § 3): diese Stellen für alle Jobsuchenden mit mindestens einem aktiven
     * Suchprofil, nach den Regeln beim neuen Sichten. Unbekannte Stellen-IDs werden übersprungen. Mehrfach
     * aufgerufen ändert sich nichts mehr: Die Sichtung wird neu berechnet, nicht neu angelegt. Speichert
     * portionsweise und leert dabei den EntityManager.
     *
     * @param list<int> $stellenIds
     */
    public function stellenSichten(array $stellenIds): Sichtenbilanz
    {
        $bilanz = new Sichtenbilanz();
        $stellenIds = array_values(array_unique($stellenIds));
        if ([] === $stellenIds) {
            return $bilanz;
        }

        $am = $this->clock->now();
        foreach ($this->suchprofilRepository->jobsuchendeMitAktivemSuchprofil() as $jobsuchenderId) {
            $this->portionsweiseSichten($jobsuchenderId, $stellenIds, $bilanz, $am);
        }

        return $bilanz;
    }

    /**
     * Eine Stelle für einen Jobsuchenden sichten, auch ohne aktives Suchprofil, nach den Regeln beim neuen Sichten;
     * die Sichtung wird angelegt oder neu berechnet und gespeichert. Anders als die übrigen Methoden leert sie den
     * EntityManager nicht. Für eine Stelle, die der Jobsuchende selbst hinzufügt (Konzept § 4.3 „Manuell“).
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
     */
    private function portionsweiseSichten(int $jobsuchenderId, array $stellenIds, Sichtenbilanz $bilanz, \DateTimeImmutable $am): void
    {
        foreach (array_chunk($stellenIds, self::PORTION) as $portion) {
            $jobsuchender = $this->entityManager->find(Jobsuchender::class, $jobsuchenderId)
                ?? throw new \RuntimeException(\sprintf('Jobsuchender %d gibt es nicht mehr.', $jobsuchenderId));
            $suchprofile = $this->suchprofilRepository->aktiveVon($jobsuchender);
            $vorhandene = $this->sichtungRepository->vonJobsuchendemZuStellen($jobsuchender, $portion);

            /** @var list<Stelle> $stellen */
            $stellen = $this->stelleRepository->findBy(['id' => $portion], ['id' => 'ASC']);
            $neueTreffer = [];
            foreach ($stellen as $stelle) {
                $sichtung = $vorhandene[(int) $stelle->getId()] ?? null;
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
