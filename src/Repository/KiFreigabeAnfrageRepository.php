<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KiFreigabeAnfrage>
 */
class KiFreigabeAnfrageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KiFreigabeAnfrage::class);
    }

    /**
     * Die Anfrage des Jobsuchenden, offen oder abgelehnt; null, wenn es keine gibt.
     */
    public function vonJobsuchendem(Jobsuchender $jobsuchender): ?KiFreigabeAnfrage
    {
        if (null === $jobsuchender->getId()) {
            return null;
        }

        return $this->findOneBy(['jobsuchender' => $jobsuchender->getId()]);
    }

    /**
     * Alle Anfragen, nach ID des Jobsuchenden (Kontenliste).
     *
     * @return array<int, KiFreigabeAnfrage>
     */
    public function alleJeJobsuchendem(): array
    {
        $jeJobsuchendem = [];
        foreach ($this->findAll() as $anfrage) {
            $jeJobsuchendem[(int) $anfrage->getJobsuchender()->getId()] = $anfrage;
        }

        return $jeJobsuchendem;
    }

    /**
     * Zahl der offenen Anfragen zugelassener Konten (#198) außerhalb der Löschfrist, also der Anfragen, die die Kontenliste
     * zeigt; ohne die des angegebenen Kontos, denn für das eigene Konto gibt es keine Freigabe.
     */
    public function anzahlOffene(Jobsuchender $ohne): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->join('a.jobsuchender', 'j')
            ->where('a.abgelehntAm IS NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('j.id <> :ohne')
            ->setParameter('ohne', (int) $ohne->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }
}
