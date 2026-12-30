<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anschreiben;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Anschreiben>
 */
class AnschreibenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Anschreiben::class);
    }

    public function vonSichtung(Sichtung $sichtung): ?Anschreiben
    {
        return $this->findOneBy(['sichtung' => $sichtung]);
    }

    /**
     * Anschreiben, deren angeforderter KI-Schritt auf das Claude-Abo wartet (#306), älteste zuerst.
     *
     * @param Jobsuchender|null $jobsuchender null = aller Konten
     *
     * @return list<Anschreiben>
     */
    public function wartenAufAbo(?Jobsuchender $jobsuchender = null): array
    {
        $abfrage = $this->createQueryBuilder('a')
            ->join('a.sichtung', 's')
            ->addSelect('s')
            ->andWhere('a.aboAuftragSeit IS NOT NULL')
            ->andWhere('a.entwurfAngefordertAm IS NOT NULL')
            ->orderBy('a.aboAuftragSeit', 'ASC')
            ->addOrderBy('a.id', 'ASC');
        if (null !== $jobsuchender) {
            $abfrage->andWhere('s.jobsuchender = :jobsuchender')->setParameter('jobsuchender', $jobsuchender);
        }

        /* @var list<Anschreiben> */
        return $abfrage->getQuery()->getResult();
    }
}
