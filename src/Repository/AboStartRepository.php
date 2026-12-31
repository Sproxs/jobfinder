<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AboStart;
use App\Entity\Jobsuchender;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AboStart>
 */
class AboStartRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AboStart::class);
    }

    public function von(Jobsuchender $jobsuchender): ?AboStart
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender]);
    }

    /**
     * Die Konten mit hinterlegtem Token, deren Starten nicht abgeschaltet ist (für den Lauf jede Minute).
     *
     * @return list<AboStart>
     */
    public function aktive(): array
    {
        /* @var list<AboStart> */
        return $this->createQueryBuilder('s')
            ->andWhere('s.abgeschaltetAm IS NULL')
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();
    }
}
