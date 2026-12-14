<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KiFreigabe>
 */
class KiFreigabeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KiFreigabe::class);
    }

    /**
     * Die Zeile des Jobsuchenden, auch eine beendete; null, wenn es keine gibt.
     */
    public function vonJobsuchendem(Jobsuchender $jobsuchender): ?KiFreigabe
    {
        if (null === $jobsuchender->getId()) {
            return null;
        }

        return $this->findOneBy(['jobsuchender' => $jobsuchender->getId()]);
    }

    /**
     * Alle Zeilen samt Admin, nach ID des Jobsuchenden (Kontenliste).
     *
     * @return array<int, KiFreigabe>
     */
    public function alleJeJobsuchendem(): array
    {
        /** @var list<KiFreigabe> $freigaben */
        $freigaben = $this->createQueryBuilder('f')
            ->addSelect('a')
            ->leftJoin('f.admin', 'a')
            ->getQuery()
            ->getResult();

        $jeJobsuchendem = [];
        foreach ($freigaben as $freigabe) {
            $jeJobsuchendem[(int) $freigabe->getJobsuchender()->getId()] = $freigabe;
        }

        return $jeJobsuchendem;
    }

    /**
     * Nicht beendete Freigaben der angegebenen Admins, samt Jobsuchendem.
     *
     * @param list<int> $adminIds
     *
     * @return list<KiFreigabe>
     */
    public function offeneDerAdmins(array $adminIds): array
    {
        if ([] === $adminIds) {
            return [];
        }

        /** @var list<KiFreigabe> $freigaben */
        $freigaben = $this->createQueryBuilder('f')
            ->addSelect('j')
            ->join('f.jobsuchender', 'j')
            ->where('IDENTITY(f.admin) IN (:admins)')
            ->andWhere('f.beendetAm IS NULL')
            ->setParameter('admins', $adminIds)
            ->getQuery()
            ->getResult();

        return $freigaben;
    }
}
