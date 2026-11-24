<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Kandidatenprofil>
 */
class KandidatenprofilRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Kandidatenprofil::class);
    }

    public function vonJobsuchendem(Jobsuchender $jobsuchender): ?Kandidatenprofil
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender]);
    }
}
