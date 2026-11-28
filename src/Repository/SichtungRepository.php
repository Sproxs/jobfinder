<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sichtung>
 */
class SichtungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sichtung::class);
    }

    /**
     * Die vorhandenen Sichtungen des Jobsuchenden zu diesen Stellen, samt Verlauf.
     *
     * @param list<int> $stellenIds
     *
     * @return array<int, Sichtung> nach ID der Stelle
     */
    public function vonJobsuchendemZuStellen(Jobsuchender $jobsuchender, array $stellenIds): array
    {
        if ([] === $stellenIds) {
            return [];
        }

        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->createQueryBuilder('si')
            ->addSelect('v')
            ->leftJoin('si.verlauf', 'v')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('IDENTITY(si.stelle) IN (:stellen)')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('stellen', $stellenIds)
            ->getQuery()
            ->getResult();

        $nachStelle = [];
        foreach ($sichtungen as $sichtung) {
            $nachStelle[(int) $sichtung->getStelle()->getId()] = $sichtung;
        }

        return $nachStelle;
    }
}
