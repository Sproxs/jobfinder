<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\VorschlagZumTrennen;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VorschlagZumTrennen>
 */
class VorschlagZumTrennenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VorschlagZumTrennen::class);
    }

    /**
     * Legt einen offenen Vorschlag an, wenn dieser Jobsuchende zu dieser Anzeige noch keinen hat (offen oder
     * entschieden). Gleichzeitige Anfragen legen höchstens einen an (UNIQUE, ON CONFLICT).
     *
     * @return bool true, wenn der Vorschlag neu ist
     */
    public function anlegen(Anzeige $anzeige, Jobsuchender $jobsuchender, \DateTimeImmutable $am): bool
    {
        $vorschlag = new VorschlagZumTrennen($anzeige, $jobsuchender, $am);

        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO vorschlag_zum_trennen (anzeige_id, jobsuchender_id, stelle_id, vorgeschlagen_am, ergebnis)
             VALUES (:anzeige, :jobsuchender, :stelle, :am, NULL)
             ON CONFLICT (anzeige_id, jobsuchender_id) DO NOTHING',
            [
                'anzeige' => $anzeige->getId(),
                'jobsuchender' => $jobsuchender->getId(),
                'stelle' => $vorschlag->getStelle()->getId(),
                'am' => $vorschlag->getVorgeschlagenAm(),
            ],
            ['am' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function vonJobsuchendemZu(Jobsuchender $jobsuchender, Anzeige $anzeige): ?VorschlagZumTrennen
    {
        return $this->findOneBy(['jobsuchender' => $jobsuchender, 'anzeige' => $anzeige]);
    }

    /**
     * Die Vorschläge des Jobsuchenden, die eine Stelle betreffen: gestellt an ihr oder zu einer Anzeige, die jetzt an
     * ihr hängt.
     *
     * @return list<VorschlagZumTrennen>
     */
    public function vonJobsuchendemAn(Jobsuchender $jobsuchender, Stelle $stelle): array
    {
        /** @var list<VorschlagZumTrennen> $vorschlaege */
        $vorschlaege = $this->createQueryBuilder('v')
            ->join('v.anzeige', 'a')
            ->where('v.jobsuchender = :jobsuchender')
            ->andWhere('v.stelle = :stelle OR a.stelle = :stelle')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('stelle', $stelle)
            ->orderBy('v.vorgeschlagenAm')
            ->addOrderBy('v.id')
            ->getQuery()
            ->getResult();

        return $vorschlaege;
    }

    /**
     * @return list<VorschlagZumTrennen>
     */
    public function offeneZu(Anzeige $anzeige): array
    {
        return $this->findBy(['anzeige' => $anzeige, 'ergebnis' => null], ['id' => 'ASC']);
    }

    /**
     * Die offenen Vorschläge, zusammengefasst je Anzeige: Zahl und ältester Zeitpunkt, der älteste zuerst.
     *
     * @return list<array{anzeigeId: int, anzahl: int, aeltester: \DateTimeImmutable}>
     */
    public function offeneJeAnzeige(): array
    {
        /** @var list<array{anzeigeId: int|string, anzahl: int|string, aeltester: string}> $zeilen */
        $zeilen = $this->createQueryBuilder('v')
            ->select('IDENTITY(v.anzeige) AS anzeigeId', 'COUNT(v.id) AS anzahl', 'MIN(v.vorgeschlagenAm) AS aeltester')
            ->where('v.ergebnis IS NULL')
            ->groupBy('v.anzeige')
            ->orderBy('aeltester')
            ->addOrderBy('anzeigeId')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $zeile): array => [
            'anzeigeId' => (int) $zeile['anzeigeId'],
            'anzahl' => (int) $zeile['anzahl'],
            'aeltester' => new \DateTimeImmutable($zeile['aeltester']),
        ], $zeilen);
    }

    /**
     * Löscht die offenen Vorschläge dieser Konten (endgültige Löschung, Konzept § 4.1). Die entschiedenen verlieren
     * beim Löschen des Kontos nur den Bezug zum Jobsuchenden (ON DELETE SET NULL).
     *
     * @param list<int> $jobsuchendeIds
     */
    public function offeneLoeschenDer(array $jobsuchendeIds): void
    {
        if ([] === $jobsuchendeIds) {
            return;
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM vorschlag_zum_trennen WHERE ergebnis IS NULL AND jobsuchender_id IN (:ids)',
            ['ids' => $jobsuchendeIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }
}
