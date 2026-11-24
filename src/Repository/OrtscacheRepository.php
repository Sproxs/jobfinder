<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Ortscache;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Ortscache>
 */
class OrtscacheRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ortscache::class);
    }

    public function speichern(Ortscache $eintrag): void
    {
        $em = $this->getEntityManager();
        $em->persist($eintrag);
        $em->flush();
    }
}
