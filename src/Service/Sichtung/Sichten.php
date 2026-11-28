<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Repository\SichtungRepository;
use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Sichten (Pipeline-Schritt 4, Konzept § 4.5): prüft Stellen gegen die aktiven Suchprofile eines
 * Jobsuchenden und legt pro Jobsuchendem und Stelle genau eine Sichtung an oder berechnet sie neu.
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
            foreach ($stellen as $stelle) {
                $bilanz->zaehlen($this->stelleSichten($jobsuchender, $stelle, $suchprofile, $vorhandene[(int) $stelle->getId()] ?? null, $am));
            }

            $this->entityManager->flush();
            $this->entityManager->clear();
        }
    }

    /**
     * Sichtet eine Stelle für einen Jobsuchenden. Speichert nicht (kein flush).
     *
     * @param list<Suchprofil> $suchprofile die aktiven Suchprofile des Jobsuchenden
     * @param Sichtung|null    $sichtung    die vorhandene Sichtung, null = neu anlegen
     */
    private function stelleSichten(Jobsuchender $jobsuchender, Stelle $stelle, array $suchprofile, ?Sichtung $sichtung, \DateTimeImmutable $am): Sichtungsaenderung
    {
        if (null === $sichtung) {
            $sichtung = new Sichtung($jobsuchender, $stelle, $am);
            $this->entityManager->persist($sichtung);
        }

        return $sichtung->ergebnisUebernehmen($this->pruefung->sichtungsergebnis($jobsuchender, $suchprofile, $stelle), $am);
    }
}
