<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Termin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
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
        $termine = $this->sortiert($this->createQueryBuilder('t'))
            ->where('t.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->getQuery()
            ->getResult();

        return $termine;
    }

    /**
     * Die Termine dieser Treffer in der Reihenfolge von vonSichtung(), nach ID der Sichtung (#214).
     *
     * @param list<Sichtung> $sichtungen
     *
     * @return array<int, list<Termin>>
     */
    public function vonSichtungen(array $sichtungen): array
    {
        if ([] === $sichtungen) {
            return [];
        }

        /** @var list<Termin> $termine */
        $termine = $this->sortiert($this->createQueryBuilder('t'))
            ->where('t.sichtung IN (:sichtungen)')
            ->setParameter('sichtungen', $sichtungen)
            ->getQuery()
            ->getResult();

        $nachSichtung = [];
        foreach ($termine as $termin) {
            $nachSichtung[(int) $termin->getSichtung()->getId()][] = $termin;
        }

        return $nachSichtung;
    }

    /**
     * Die Termine an allen Treffern des Jobsuchenden mit Datum von $von bis $bis (beide eingeschlossen), samt
     * Treffer und Stelle, in der Reihenfolge von vonSichtung() (#214, „Nächste Termine“).
     *
     * @return list<Termin>
     */
    public function vonJobsuchendemZwischen(Jobsuchender $jobsuchender, \DateTimeImmutable $von, \DateTimeImmutable $bis): array
    {
        /** @var list<Termin> $termine */
        $termine = $this->sortiert($this->createQueryBuilder('t'))
            ->addSelect('si', 'st')
            ->join('t.sichtung', 'si')
            ->join('si.stelle', 'st')
            ->where('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->andWhere('t.datum >= :von')
            ->andWhere('t.datum <= :bis')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('von', $von->format('Y-m-d'))
            ->setParameter('bis', $bis->format('Y-m-d'))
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

    /**
     * Nach Datum und Uhrzeit; ganztägige vor denen mit Uhrzeit am selben Tag, bei Gleichstand in der Reihenfolge des
     * Anlegens.
     */
    private function sortiert(QueryBuilder $abfrage): QueryBuilder
    {
        return $abfrage
            ->addSelect('CASE WHEN t.uhrzeit IS NULL THEN 0 ELSE 1 END AS HIDDEN mitUhrzeit')
            ->orderBy('t.datum', 'ASC')
            ->addOrderBy('mitUhrzeit', 'ASC')
            ->addOrderBy('t.uhrzeit', 'ASC')
            ->addOrderBy('t.id', 'ASC');
    }
}
