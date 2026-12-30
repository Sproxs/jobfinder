<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AboSchluessel;
use App\Entity\Jobsuchender;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AboSchluessel>
 */
class AboSchluesselRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AboSchluessel::class);
    }

    /**
     * Der gültige Schlüssel mit diesem Wert; null, wenn es keinen gibt. Ein widerrufener ist gelöscht.
     */
    public function gueltigerMit(string $schluessel): ?AboSchluessel
    {
        if ('' === $schluessel) {
            return null;
        }

        return $this->findOneBy(['schluesselHash' => AboSchluessel::hashFuer($schluessel)]);
    }

    public function gueltigerVon(Jobsuchender $jobsuchender): ?AboSchluessel
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender], ['id' => 'DESC']);
    }

    /**
     * Löscht alle Schlüssel des Kontos (Widerruf, Frage 2 des PO vom 30.12.2026).
     *
     * @return int wie viele es waren
     */
    public function alleLoeschen(Jobsuchender $jobsuchender): int
    {
        return $this->createQueryBuilder('s')
            ->delete()
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender)
            ->getQuery()
            ->execute();
    }
}
