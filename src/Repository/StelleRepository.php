<?php

declare(strict_types=1);

namespace App\Repository;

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
}
