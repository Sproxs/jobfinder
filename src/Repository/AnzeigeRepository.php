<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anzeige;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Anzeige>
 */
class AnzeigeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Anzeige::class);
    }
}
