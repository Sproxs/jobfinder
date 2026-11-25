<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QuellenLauf;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuellenLauf>
 */
class QuellenLaufRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuellenLauf::class);
    }

    /**
     * Die zuletzt gestarteten Läufe, neueste zuerst.
     *
     * @return list<QuellenLauf>
     */
    public function letzte(int $anzahl): array
    {
        /** @var list<QuellenLauf> $laeufe */
        $laeufe = $this->createQueryBuilder('l')
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($anzahl)
            ->getQuery()
            ->getResult();

        return $laeufe;
    }
}
