<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Dokument;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Dokumente eines Jobsuchenden. Listen und Summen lesen den Inhalt nicht mit (bis zu 50 MB je Konto); nur
 * vonJobsuchendem() lädt das ganze Dokument.
 *
 * @extends ServiceEntityRepository<Dokument>
 *
 * @phpstan-type Zeile array{id: int, art: DokumentArt|string, name: string, dateiname: string, mimeTyp: string, groesse: int, standard: bool, hochgeladenAm: \DateTimeImmutable, sichtungId: ?int}
 */
class DokumentRepository extends ServiceEntityRepository
{
    private const string SPALTEN = 'd.id, d.art, d.name, d.dateiname, d.mimeTyp, d.groesse, d.standard, d.hochgeladenAm, IDENTITY(d.sichtung) AS sichtungId';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Dokument::class);
    }

    /**
     * Die allgemeinen Dokumente des Jobsuchenden (ohne Treffer) ohne Inhalt, in der Reihenfolge des Hochladens.
     *
     * @return list<Zeile>
     */
    public function zeilen(Jobsuchender $jobsuchender): array
    {
        /** @var list<Zeile> $zeilen */
        $zeilen = $this->createQueryBuilder('d')
            ->select(self::SPALTEN)
            ->where('d.jobsuchender = :jobsuchender')
            ->andWhere('d.sichtung IS NULL')
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('d.hochgeladenAm', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $zeilen;
    }

    /**
     * Die Dokumente, die in der Mappe eines Treffers zur Wahl stehen: die allgemeinen des Jobsuchenden und die dieses
     * Treffers, ohne Inhalt, in der Reihenfolge des Hochladens.
     *
     * @return list<Zeile>
     */
    public function zeilenFuerMappe(Sichtung $sichtung): array
    {
        /** @var list<Zeile> $zeilen */
        $zeilen = $this->createQueryBuilder('d')
            ->select(self::SPALTEN)
            ->where('d.jobsuchender = :jobsuchender')
            ->andWhere('d.sichtung IS NULL OR d.sichtung = :sichtung')
            ->setParameter('jobsuchender', $sichtung->getJobsuchender())
            ->setParameter('sichtung', $sichtung)
            ->orderBy('d.hochgeladenAm', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $zeilen;
    }

    /**
     * Die Dokumente der Art einer Sichtung ohne Inhalt (etwa ihr Anschreiben), in der Reihenfolge des Hochladens.
     *
     * @return list<Zeile>
     */
    public function zeilenDerSichtung(Sichtung $sichtung, DokumentArt $art): array
    {
        /** @var list<Zeile> $zeilen */
        $zeilen = $this->createQueryBuilder('d')
            ->select(self::SPALTEN)
            ->where('d.sichtung = :sichtung')
            ->andWhere('d.art = :art')
            ->setParameter('sichtung', $sichtung)
            ->setParameter('art', $art)
            ->orderBy('d.hochgeladenAm', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $zeilen;
    }

    /**
     * Welche der IDs noch Dokumente des Jobsuchenden sind.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function vorhandeneIds(Jobsuchender $jobsuchender, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<int> $vorhanden */
        $vorhanden = $this->createQueryBuilder('d')
            ->select('d.id')
            ->where('d.jobsuchender = :jobsuchender')
            ->andWhere('d.id IN (:ids)')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $vorhanden);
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
            ->select(self::SPALTEN)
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
