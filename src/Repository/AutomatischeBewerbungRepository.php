<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AutomatischeBewerbung>
 */
class AutomatischeBewerbungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AutomatischeBewerbung::class);
    }

    public function vonSichtung(Sichtung $sichtung): ?AutomatischeBewerbung
    {
        return $this->findOneBy(['sichtung' => $sichtung]);
    }

    /**
     * Vorbereitungen, die das Tageslimit vor dem angegebenen Zeitpunkt (Beginn des heutigen Kalendertags) angehalten hat,
     * älteste zuerst.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function vomTageslimitAngehaltenVor(\DateTimeImmutable $vor): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.zustand = :zustand')
            ->andWhere('b.tageslimitErreichtAm IS NOT NULL')
            ->andWhere('b.tageslimitErreichtAm < :vor')
            ->setParameter('zustand', AutomatischeBewerbungZustand::WirdVorbereitet)
            ->setParameter('vor', $vor)
            ->orderBy('b.angestossenAm', 'ASC')
            ->addOrderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Vorbereitungen, deren nächster Schritt auf das Claude-Abo wartet (#306), älteste zuerst.
     *
     * @param Jobsuchender|null $jobsuchender null = aller Konten
     *
     * @return list<AutomatischeBewerbung>
     */
    public function wartenAufAbo(?Jobsuchender $jobsuchender = null): array
    {
        $abfrage = $this->createQueryBuilder('b')
            ->join('b.sichtung', 's')
            ->addSelect('s')
            ->andWhere('b.zustand = :zustand')
            ->andWhere('b.aboAuftragSeit IS NOT NULL')
            ->setParameter('zustand', AutomatischeBewerbungZustand::WirdVorbereitet)
            ->orderBy('b.aboAuftragSeit', 'ASC')
            ->addOrderBy('b.id', 'ASC');
        if (null !== $jobsuchender) {
            $abfrage->andWhere('s.jobsuchender = :jobsuchender')->setParameter('jobsuchender', $jobsuchender);
        }

        /* @var list<AutomatischeBewerbung> */
        return $abfrage->getQuery()->getResult();
    }
}
