<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Bewertung>
 */
class BewertungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bewertung::class);
    }

    /**
     * Ob die Sichtung schon mindestens eine Bewertung hat.
     */
    public function hatBewertung(Sichtung $sichtung): bool
    {
        return $this->count(['sichtung' => $sichtung]) > 0;
    }

    /**
     * Welche dieser Sichtungen schon mindestens eine Bewertung haben.
     *
     * @param list<int> $sichtungIds
     *
     * @return list<int> IDs der Sichtungen mit Bewertung
     */
    public function sichtungenMitBewertung(array $sichtungIds): array
    {
        if ([] === $sichtungIds) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.sichtung)')
            ->andWhere('b.sichtung IN (:sichtungen)')
            ->setParameter('sichtungen', $sichtungIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Die aktuellen Bewertungen dieser Sichtungen (wie aktuelleVon()), in einer Abfrage.
     *
     * @param list<int> $sichtungIds
     *
     * @return array<int, Bewertung> nach ID der Sichtung; Sichtungen ohne Bewertung fehlen
     */
    public function aktuelleVonSichtungen(array $sichtungIds): array
    {
        if ([] === $sichtungIds) {
            return [];
        }

        /** @var list<Bewertung> $bewertungen */
        $bewertungen = $this->createQueryBuilder('b')
            ->andWhere('b.sichtung IN (:sichtungen)')
            ->setParameter('sichtungen', $sichtungIds)
            ->orderBy('b.erstelltAm', 'ASC')
            ->addOrderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();

        // Aufsteigend sortiert: Die zuletzt gesetzte Bewertung pro Sichtung ist die aktuelle.
        $aktuelle = [];
        foreach ($bewertungen as $bewertung) {
            $aktuelle[(int) $bewertung->getSichtung()->getId()] = $bewertung;
        }

        return $aktuelle;
    }

    /**
     * Wie viele offene Treffer (Bewerbungsstand Neu oder Interessant, Konzept § 4.6) des Jobsuchenden eine aktuelle
     * Bewertung haben, die vor diesem Zeitpunkt entstand, z. B. vor der letzten Änderung am Kandidatenprofil.
     */
    public function offeneAelterAls(Jobsuchender $jobsuchender, \DateTimeImmutable $zeitpunkt): int
    {
        /** @var int|string $anzahl */
        $anzahl = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM sichtung si
             JOIN LATERAL (SELECT b.erstellt_am FROM bewertung b WHERE b.sichtung_id = si.id ORDER BY b.erstellt_am DESC, b.id DESC LIMIT 1) ab ON true
             WHERE si.jobsuchender_id = :jobsuchender AND si.ist_treffer = true AND si.bewerbungsstand IN (:offen) AND ab.erstellt_am < :zeitpunkt',
            [
                'jobsuchender' => $jobsuchender->getId(),
                'offen' => [Bewerbungsstand::Neu->value, Bewerbungsstand::Interessant->value],
                // Gespeichert sind die Zeitpunkte ohne Zeitzone in der von PHP (Bewertung::__construct()).
                'zeitpunkt' => $zeitpunkt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            ],
            ['offen' => ArrayParameterType::STRING],
        );

        return (int) $anzahl;
    }

    /**
     * Alle Bewertungen der Sichtung, die aktuelle zuerst (neueste, bei gleichem Zeitpunkt die zuletzt angelegte).
     *
     * @return list<Bewertung>
     */
    public function vonSichtung(Sichtung $sichtung): array
    {
        /** @var list<Bewertung> $bewertungen */
        $bewertungen = $this->createQueryBuilder('b')
            ->andWhere('b.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('b.erstelltAm', 'DESC')
            ->addOrderBy('b.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $bewertungen;
    }

    /**
     * Die aktuelle Bewertung der Sichtung: die neueste (Konzept § 4.6), bei gleichem Zeitpunkt die zuletzt angelegte.
     */
    public function aktuelleVon(Sichtung $sichtung): ?Bewertung
    {
        $bewertung = $this->createQueryBuilder('b')
            ->andWhere('b.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('b.erstelltAm', 'DESC')
            ->addOrderBy('b.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        \assert(null === $bewertung || $bewertung instanceof Bewertung);

        return $bewertung;
    }
}
