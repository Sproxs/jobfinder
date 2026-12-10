<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Bewertung;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Bewertung>
 */
class BewertungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bewertung::class);
    }

    /**
     * Die aktuelle Bewertung der Sichtung: die neueste (Konzept § 4.6), bei gleichem Zeitpunkt die zuletzt angelegte.
     */
    public function aktuelleVon(Sichtung $sichtung): ?Bewertung
    {
        $bewertung = $this->createQueryBuilder('b')
            ->andWhere('b.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('b.erstelltAm', 'DESC')
            ->addOrderBy('b.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        \assert(null === $bewertung || $bewertung instanceof Bewertung);

        return $bewertung;
    }
}
