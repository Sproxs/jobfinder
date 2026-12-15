<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Mappe;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Festgehaltene Downloads der Bewerbungsmappe (#217).
 *
 * @extends ServiceEntityRepository<Mappe>
 */
class MappeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Mappe::class);
    }

    /**
     * Die Mappen eines Treffers, neueste zuerst.
     *
     * @return list<Mappe>
     */
    public function vonSichtung(Sichtung $sichtung): array
    {
        /** @var list<Mappe> $mappen */
        $mappen = $this->createQueryBuilder('m')
            ->where('m.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('m.heruntergeladenAm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $mappen;
    }
}
