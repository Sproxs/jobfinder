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
     * Der gültige Schlüssel mit diesem Wert; null, wenn es keinen gibt oder er widerrufen ist.
     */
    public function gueltigerMit(string $schluessel): ?AboSchluessel
    {
        if ('' === $schluessel) {
            return null;
        }
        $gefunden = $this->findOneBy(['schluesselHash' => AboSchluessel::hashFuer($schluessel)]);

        return true === $gefunden?->istGueltig() ? $gefunden : null;
    }

    public function gueltigerVon(Jobsuchender $jobsuchender): ?AboSchluessel
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender, 'widerrufenAm' => null], ['id' => 'DESC']);
    }
}
