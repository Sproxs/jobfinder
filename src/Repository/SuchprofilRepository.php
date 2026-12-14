<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Suchprofile werden immer über ihren Jobsuchenden geladen, damit niemand fremde sieht.
 *
 * @extends ServiceEntityRepository<Suchprofil>
 */
class SuchprofilRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Suchprofil::class);
    }

    /**
     * @return list<Suchprofil> nach Name sortiert
     */
    public function vonJobsuchendem(Jobsuchender $jobsuchender): array
    {
        /** @var list<Suchprofil> $suchprofile */
        $suchprofile = $this->createQueryBuilder('s')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('LOWER(s.name)')
            ->addOrderBy('s.id')
            ->getQuery()
            ->getResult();

        return $suchprofile;
    }

    /**
     * Alle Suchprofile aller Jobsuchenden samt Jobsuchendem (für den Wohnort), auch inaktive und die von Konten in
     * der Löschfrist: alles, woraus heute eine Abfrage stammen kann (endgültige Löschung, Konzept § 4.1).
     *
     * @return list<Suchprofil> nach ID sortiert
     */
    public function alleMitJobsuchendem(): array
    {
        /** @var list<Suchprofil> $suchprofile */
        $suchprofile = $this->createQueryBuilder('s')
            ->addSelect('j')
            ->join('s.jobsuchender', 'j')
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();

        return $suchprofile;
    }

    /**
     * Aktive Suchprofile aller Jobsuchenden samt Jobsuchendem (für den Wohnort), für die Abfragen an die Quellen.
     * Konten in der Löschfrist und wartende Konten ruhen: Ihre Suchprofile ergeben keine Abfragen (Konzept § 3
     * und § 4.1, ADR 0007 E5, ADR 0009).
     *
     * @return list<Suchprofil> nach ID sortiert
     */
    public function aktive(): array
    {
        /** @var list<Suchprofil> $suchprofile */
        $suchprofile = $this->createQueryBuilder('s')
            ->addSelect('j')
            ->join('s.jobsuchender', 'j')
            ->andWhere('s.aktiv = true')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();

        return $suchprofile;
    }

    /**
     * IDs der Jobsuchenden mit mindestens einem aktiven Suchprofil, für das Sichten nach dem Zuordnen. Für Konten
     * in der Löschfrist und wartende Konten wird nicht gesichtet (Konzept § 4.5, ADR 0009).
     *
     * @return list<int> aufsteigend
     */
    public function jobsuchendeMitAktivemSuchprofil(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('DISTINCT IDENTITY(s.jobsuchender) AS id')
            ->join('s.jobsuchender', 'j')
            ->andWhere('s.aktiv = true')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->orderBy('id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Die aktiven Suchprofile eines Jobsuchenden, gegen die seine Stellen gesichtet werden.
     *
     * @return list<Suchprofil> nach ID sortiert
     */
    public function aktiveVon(Jobsuchender $jobsuchender): array
    {
        /** @var list<Suchprofil> $suchprofile */
        $suchprofile = $this->createQueryBuilder('s')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->andWhere('s.aktiv = true')
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();

        return $suchprofile;
    }

    /**
     * Null, wenn es das Suchprofil nicht gibt oder es einem anderen Jobsuchenden gehört.
     */
    public function einesJobsuchenden(int $id, Jobsuchender $jobsuchender): ?Suchprofil
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender]);
    }
}
