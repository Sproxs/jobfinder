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

    /**
     * Welche der externen IDs es bei dieser Quelle schon als Anzeige gibt.
     *
     * @param list<string> $externeIds
     *
     * @return list<string>
     */
    public function vorhandeneExterneIds(string $quelle, array $externeIds): array
    {
        if ([] === $externeIds) {
            return [];
        }

        $vorhanden = [];
        // In Blöcken, damit die Parameterliste der Abfrage nicht beliebig lang wird.
        foreach (array_chunk(array_values(array_unique($externeIds)), 1000) as $block) {
            /** @var list<string> $ids */
            $ids = $this->createQueryBuilder('a')
                ->select('a.externeId')
                ->where('a.quelle = :quelle')
                ->andWhere('a.externeId IN (:ids)')
                ->setParameter('quelle', $quelle)
                ->setParameter('ids', $block)
                ->getQuery()
                ->getSingleColumnResult();
            $vorhanden = [...$vorhanden, ...$ids];
        }

        return $vorhanden;
    }
}
