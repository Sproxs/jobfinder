<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Das eigene Postfach eines Jobsuchenden (#301).
 *
 * @extends ServiceEntityRepository<Postfach>
 */
class PostfachRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Postfach::class);
    }

    public function vonJobsuchendem(Jobsuchender $jobsuchender): ?Postfach
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender]);
    }
}
