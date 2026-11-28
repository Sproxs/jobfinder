<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Stelle>
 */
class StelleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Stelle::class);
    }

    /**
     * Die zuletzt gesehene Stelle mit diesem Fingerprint, wenn sie seit `$gesehenSeit` gesehen
     * wurde (Konzept § 4.4 Punkt 2); sonst null.
     */
    public function zuletztGeseheneMitFingerprint(string $fingerprint, \DateTimeImmutable $gesehenSeit): ?Stelle
    {
        $stelle = $this->createQueryBuilder('s')
            ->where('s.fingerprint = :fingerprint')
            ->andWhere('s.zuletztGesehen >= :seit')
            ->setParameter('fingerprint', $fingerprint)
            ->setParameter('seit', $gesehenSeit, Types::DATETIME_IMMUTABLE)
            ->orderBy('s.zuletztGesehen', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stelle instanceof Stelle ? $stelle : null;
    }

    /**
     * Alle noch ausgeschriebenen Stellen (Testlauf, Konzept § 4.2).
     *
     * @return list<int> IDs, aufsteigend
     */
    public function idsNochAusgeschrieben(): array
    {
        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->where('s.nichtMehrAusgeschriebenSeit IS NULL')
            ->orderBy('s.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Die Stellen mit diesen IDs samt ihren Orten in einer Abfrage, nach ID.
     *
     * @param list<int> $ids
     *
     * @return list<Stelle>
     */
    public function mitOrten(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Stelle> $stellen */
        $stellen = $this->createQueryBuilder('s')
            ->addSelect('o')
            ->leftJoin('s.orte', 'o')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();

        return $stellen;
    }

    /**
     * Die Stellen, die neues Sichten für den Jobsuchenden prüft (Konzept § 3, § 4.5): alle noch
     * ausgeschriebenen Stellen plus alle seine Treffer ab „Interessant“.
     *
     * @return list<int> IDs, aufsteigend
     */
    public function idsZumNeuenSichten(Jobsuchender $jobsuchender): array
    {
        $treffer = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(Sichtung::class, 'si')
            ->andWhere('si.stelle = s')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->andWhere('si.bewerbungsstand <> :neu');

        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->where('s.nichtMehrAusgeschriebenSeit IS NULL')
            ->orWhere(\sprintf('EXISTS (%s)', $treffer->getDQL()))
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('neu', Bewerbungsstand::Neu->value)
            ->orderBy('s.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
