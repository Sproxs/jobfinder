<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Sichtung;
use App\Entity\Termin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Termine an Treffern (#212, Konzept § 4.11).
 *
 * @extends ServiceEntityRepository<Termin>
 */
class TerminRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Termin::class);
    }

    /**
     * Die Termine eines Treffers nach Datum und Uhrzeit; ganztägige vor denen mit Uhrzeit am selben Tag, bei
     * Gleichstand in der Reihenfolge des Anlegens.
     *
     * @return list<Termin>
     */
    public function vonSichtung(Sichtung $sichtung): array
    {
        /** @var list<Termin> $termine */
        $termine = $this->createQueryBuilder('t')
            ->addSelect('CASE WHEN t.uhrzeit IS NULL THEN 0 ELSE 1 END AS HIDDEN mitUhrzeit')
            ->where('t.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('t.datum', 'ASC')
            ->addOrderBy('mitUhrzeit', 'ASC')
            ->addOrderBy('t.uhrzeit', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $termine;
    }

    /**
     * Ein Termin dieses Treffers; null, wenn es ihn nicht gibt oder er zu einem anderen Treffer gehört.
     */
    public function vonSichtungMitId(Sichtung $sichtung, int $id): ?Termin
    {
        return $this->findOneBy(['id' => $id, 'sichtung' => $sichtung]);
    }
}
