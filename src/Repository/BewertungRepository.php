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
     * Ob die Sichtung schon mindestens eine Bewertung hat.
     */
    public function hatBewertung(Sichtung $sichtung): bool
    {
        return $this->count(['sichtung' => $sichtung]) > 0;
    }

    /**
     * Welche dieser Sichtungen schon mindestens eine Bewertung haben.
     *
     * @param list<int> $sichtungIds
     *
     * @return list<int> IDs der Sichtungen mit Bewertung
     */
    public function sichtungenMitBewertung(array $sichtungIds): array
    {
        if ([] === $sichtungIds) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.sichtung)')
            ->andWhere('b.sichtung IN (:sichtungen)')
            ->setParameter('sichtungen', $sichtungIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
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
