<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Dokument;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Dokumente eines Jobsuchenden. Listen und Summen lesen den Inhalt nicht mit (bis zu 50 MB je Konto); nur
 * vonJobsuchendem() lädt das ganze Dokument.
 *
 * @extends ServiceEntityRepository<Dokument>
 *
 * @phpstan-type Zeile array{id: int, art: DokumentArt|string, name: string, dateiname: string, mimeTyp: string, groesse: int, standard: bool, hochgeladenAm: \DateTimeImmutable}
 */
class DokumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Dokument::class);
    }

    /**
     * Alle Dokumente des Jobsuchenden ohne Inhalt, in der Reihenfolge des Hochladens.
     *
     * @return list<Zeile>
     */
    public function zeilen(Jobsuchender $jobsuchender): array
    {
        /** @var list<Zeile> $zeilen */
        $zeilen = $this->createQueryBuilder('d')
            ->select('d.id, d.art, d.name, d.dateiname, d.mimeTyp, d.groesse, d.standard, d.hochgeladenAm')
            ->where('d.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('d.hochgeladenAm', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $zeilen;
    }

    /**
     * Ein Dokument des Jobsuchenden ohne Inhalt; null, wenn es nicht ihm gehört oder nicht existiert.
     *
     * @return Zeile|null
     */
    public function zeile(Jobsuchender $jobsuchender, int $id): ?array
    {
        /** @var list<Zeile> $zeilen */
        $zeilen = $this->createQueryBuilder('d')
            ->select('d.id, d.art, d.name, d.dateiname, d.mimeTyp, d.groesse, d.standard, d.hochgeladenAm')
            ->where('d.jobsuchender = :jobsuchender')
            ->andWhere('d.id = :id')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('id', $id)
            ->getQuery()
            ->getArrayResult();

        return $zeilen[0] ?? null;
    }

    /**
     * Das ganze Dokument samt Inhalt; null, wenn es nicht dem Jobsuchenden gehört oder nicht existiert.
     */
    public function vonJobsuchendem(Jobsuchender $jobsuchender, int $id): ?Dokument
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender]);
    }

    /**
     * Summe der Dateigrößen (vor der Verschlüsselung) aller Dokumente des Jobsuchenden in Byte.
     */
    public function belegt(Jobsuchender $jobsuchender): int
    {
        $summe = $this->createQueryBuilder('d')
            ->select('COALESCE(SUM(d.groesse), 0)')
            ->where('d.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender)
            ->getQuery()
            ->getSingleScalarResult();
        \assert(is_numeric($summe));

        return (int) $summe;
    }

    /**
     * Löscht das Dokument, wenn es dem Jobsuchenden gehört.
     *
     * @return bool false, wenn es nicht ihm gehört oder nicht existiert
     */
    public function loeschen(Jobsuchender $jobsuchender, int $id): bool
    {
        /** @var int $geloescht */
        $geloescht = $this->createQueryBuilder('d')
            ->delete()
            ->where('d.jobsuchender = :jobsuchender')
            ->andWhere('d.id = :id')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();

        return $geloescht > 0;
    }
}
