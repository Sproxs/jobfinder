<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anschreiben;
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
}
