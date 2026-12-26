<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AbfrageAnzeige;
use App\Entity\Anzeige;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Anzeige>
 */
class AnzeigeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Anzeige::class);
    }

    /**
     * Welche der externen IDs es bei dieser Quelle schon als Anzeige gibt.
     *
     * @param list<string> $externeIds
     *
     * @return list<string>
     */
    public function vorhandeneExterneIds(string $quelle, array $externeIds): array
    {
        if ([] === $externeIds) {
            return [];
        }

        $vorhanden = [];
        // In Blöcken, damit die Parameterliste der Abfrage nicht beliebig lang wird.
        foreach (array_chunk(array_values(array_unique($externeIds)), 1000) as $block) {
            /** @var list<string> $ids */
            $ids = $this->createQueryBuilder('a')
                ->select('a.externeId')
                ->where('a.quelle = :quelle')
                ->andWhere('a.externeId IN (:ids)')
                ->setParameter('quelle', $quelle)
                ->setParameter('ids', $block)
                ->getQuery()
                ->getSingleColumnResult();
            $vorhanden = [...$vorhanden, ...$ids];
        }

        return $vorhanden;
    }

    /**
     * Aktive Anzeigen der Quelle, die zur Abfrage gehören (AbfrageAnzeige) und seit $seit von keinem Lauf
     * mehr gesehen wurden. Kandidaten für den Voll-Abgleich (Konzept § 4.3).
     *
     * @return list<Anzeige>
     */
    public function aktiveDerAbfrageNichtGesehenSeit(string $quelle, string $abfrageSchluessel, \DateTimeImmutable $seit): array
    {
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->createQueryBuilder('a')
            ->addSelect('s')
            ->join('a.stelle', 's')
            ->where('a.quelle = :quelle')
            ->andWhere('a.verschwundenSeit IS NULL')
            ->andWhere('a.zuletztGesehen < :seit')
            ->andWhere('EXISTS (SELECT z.id FROM '.AbfrageAnzeige::class.' z WHERE z.anzeige = a AND z.abfrageSchluessel = :schluessel)')
            ->setParameter('quelle', $quelle)
            ->setParameter('seit', $seit, Types::DATETIME_IMMUTABLE)
            ->setParameter('schluessel', $abfrageSchluessel)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $anzeigen;
    }

    /**
     * Aktive Anzeigen der Quelle, die schon vor $vor aktiv waren (`Anzeige::getAktivSeit()`: erstes Abrufen oder
     * letztes Wiederauftauchen). Kandidaten für das Ende der Laufzeit von Arbeitnow-Anzeigen (Konzept § 4.3).
     *
     * @return list<Anzeige>
     */
    public function aktiveAktivSeitVor(string $quelle, \DateTimeImmutable $vor): array
    {
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->createQueryBuilder('a')
            ->addSelect('s')
            ->join('a.stelle', 's')
            ->where('a.quelle = :quelle')
            ->andWhere('a.verschwundenSeit IS NULL')
            ->andWhere('COALESCE(a.wiederAktivSeit, a.abgerufenAm) < :vor')
            ->setParameter('quelle', $quelle)
            ->setParameter('vor', $vor, Types::DATETIME_IMMUTABLE)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $anzeigen;
    }

    /**
     * Aktive Anzeigen dieser Quellen, die zuletzt vor $vor gesehen wurden, also bei Anzeigen aus Mails: deren letzte
     * Mail vor $vor kam. Mit ihrer Stelle und ihrem Empfänger; Kandidaten für das Ende der Laufzeit von Anzeigen aus
     * Mails (Konzept § 4.3 „Laufzeit“).
     *
     * @param list<string> $quellen
     *
     * @return list<Anzeige>
     */
    public function aktiveZuletztGesehenVor(array $quellen, \DateTimeImmutable $vor): array
    {
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->createQueryBuilder('a')
            ->addSelect('s', 'j')
            ->join('a.stelle', 's')
            ->leftJoin('a.hinzugefuegtVon', 'j')
            ->where('a.quelle IN (:quellen)')
            ->andWhere('a.verschwundenSeit IS NULL')
            ->andWhere('a.zuletztGesehen < :vor')
            ->setParameter('quellen', $quellen)
            ->setParameter('vor', $vor, Types::DATETIME_IMMUTABLE)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $anzeigen;
    }

    /**
     * Aktive Anzeigen der Quelle, die zu keiner der laufenden Abfragen gehören (auch die ganz ohne Eintrag in
     * AbfrageAnzeige) und seit $seit von keinem Lauf mehr gesehen wurden. Kandidaten für den Abschluss des
     * Voll-Abgleichs: Ihre Abfragen laufen alle nicht mehr (Konzept § 4.3).
     *
     * @param list<string> $laufendeAbfrageSchluessel
     *
     * @return list<Anzeige>
     */
    public function aktiveOhneLaufendeAbfrageNichtGesehenSeit(string $quelle, array $laufendeAbfrageSchluessel, \DateTimeImmutable $seit): array
    {
        $abfrage = $this->createQueryBuilder('a')
            ->addSelect('s')
            ->join('a.stelle', 's')
            ->where('a.quelle = :quelle')
            ->andWhere('a.verschwundenSeit IS NULL')
            ->andWhere('a.zuletztGesehen < :seit')
            ->setParameter('quelle', $quelle)
            ->setParameter('seit', $seit, Types::DATETIME_IMMUTABLE)
            ->orderBy('a.id', 'ASC');
        if ([] !== $laufendeAbfrageSchluessel) {
            $abfrage
                ->andWhere('NOT EXISTS (SELECT z.id FROM '.AbfrageAnzeige::class.' z WHERE z.anzeige = a AND z.abfrageSchluessel IN (:schluessel))')
                ->setParameter('schluessel', $laufendeAbfrageSchluessel, ArrayParameterType::STRING);
        }

        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $abfrage->getQuery()->getResult();

        return $anzeigen;
    }

    /**
     * Zahl der Stellen mit mindestens einer aktiven Anzeige gleich welcher Quelle, serverweit (Auslastung,
     * Konzept § 4.7). Das ist nicht „noch ausgeschrieben“: Das gilt je Jobsuchendem (Glossar).
     */
    public function anzahlStellenMitAktiverAnzeige(): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(DISTINCT IDENTITY(a.stelle))')
            ->where('a.verschwundenSeit IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
