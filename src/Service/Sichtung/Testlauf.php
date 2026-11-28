<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Repository\StelleRepository;
use App\Service\Suchprofil\SuchprofilAngaben;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Testlauf (Konzept § 4.2): prüft die Angaben eines (auch ungespeicherten) Suchprofils gegen alle noch
 * ausgeschriebenen Stellen, mit derselben Prüflogik wie das Sichten (Suchprofilpruefung), und speichert
 * nichts. Ob das Suchprofil aktiv ist, spielt keine Rolle.
 *
 * Die Stellen werden portionsweise geladen und danach vom EntityManager gelöst, damit auch viele Stellen in
 * den Speicher passen; vorher geladene Stellen sind danach nicht mehr verwaltet.
 */
final class Testlauf
{
    /** Höchstens so viele durchkommende Stellen stehen in der Liste. */
    public const int MAX_DURCHKOMMENDE = 50;

    /** Höchstens so viele Beispiele pro Kriterium. */
    public const int MAX_BEISPIELE = 5;

    /** So viele Stellen pro Portion. */
    private const int PORTION = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StelleRepository $stelleRepository,
        private readonly Suchprofilpruefung $pruefung,
        private readonly ClockInterface $clock,
    ) {
    }

    public function durchfuehren(Jobsuchender $jobsuchender, SuchprofilAngaben $angaben): Testlaufergebnis
    {
        $geprueft = 0;
        $durchkommende = [];
        /** @var array<string, array{anzahl: int, beispiele: list<TestlaufStelle>}> $gruppen */
        $gruppen = [];

        foreach ($this->stellenPruefen($jobsuchender, $angaben) as $stelle) {
            ++$geprueft;
            if ($stelle->istDurchgekommen()) {
                $durchkommende[] = $stelle;
                continue;
            }

            $kriterien = array_unique(array_map(static fn (GescheitertesKriterium $g): string => $g->kriterium->value, $stelle->gescheitert));
            foreach ($kriterien as $kriterium) {
                $gruppe = $gruppen[$kriterium] ?? ['anzahl' => 0, 'beispiele' => []];
                ++$gruppe['anzahl'];
                if (\count($gruppe['beispiele']) < self::MAX_BEISPIELE) {
                    $gruppe['beispiele'][] = $stelle;
                }
                $gruppen[$kriterium] = $gruppe;
            }
        }

        usort($durchkommende, self::naechstgelegeneZuerst(...));

        $kriterien = [];
        foreach (Kriterium::cases() as $kriterium) {
            if (isset($gruppen[$kriterium->value])) {
                $kriterien[] = new TestlaufKriterium($kriterium, $gruppen[$kriterium->value]['anzahl'], $gruppen[$kriterium->value]['beispiele']);
            }
        }

        return new Testlaufergebnis($geprueft, \count($durchkommende), \array_slice($durchkommende, 0, self::MAX_DURCHKOMMENDE), $kriterien);
    }

    /**
     * Das Ergebnis für jede noch ausgeschriebene Stelle, nach Stellen-ID.
     *
     * @return \Generator<int, TestlaufStelle>
     */
    public function stellenPruefen(Jobsuchender $jobsuchender, SuchprofilAngaben $angaben): \Generator
    {
        // Nur im Speicher: Das Suchprofil wird nie persistiert.
        $suchprofil = new Suchprofil($jobsuchender, $this->clock->now());
        $suchprofil->aendern($angaben, $this->clock->now());

        foreach (array_chunk($this->stelleRepository->idsNochAusgeschrieben(), self::PORTION) as $ids) {
            $stellen = $this->stelleRepository->mitOrten($ids);
            foreach ($stellen as $stelle) {
                $lage = $this->pruefung->ortslage($jobsuchender, $stelle);

                yield new TestlaufStelle(
                    (int) $stelle->getId(),
                    $stelle->getTitel(),
                    $stelle->getFirma(),
                    $lage->entfernungKm,
                    $this->pruefung->gescheiterteKriterien($suchprofil, $stelle, $lage),
                );
            }

            foreach ($stellen as $stelle) {
                foreach ($stelle->getOrte() as $ort) {
                    $this->entityManager->detach($ort);
                }
                $this->entityManager->detach($stelle);
            }
        }
    }

    private static function naechstgelegeneZuerst(TestlaufStelle $a, TestlaufStelle $b): int
    {
        return [null === $a->entfernungKm, $a->entfernungKm, $a->stelleId] <=> [null === $b->entfernungKm, $b->entfernungKm, $b->stelleId];
    }
}
