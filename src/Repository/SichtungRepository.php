<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Service\Trefferliste\Trefferfilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sichtung>
 */
class SichtungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sichtung::class);
    }

    /**
     * Die vorhandenen Sichtungen des Jobsuchenden zu diesen Stellen, samt Verlauf.
     *
     * @param list<int> $stellenIds
     *
     * @return array<int, Sichtung> nach ID der Stelle
     */
    public function vonJobsuchendemZuStellen(Jobsuchender $jobsuchender, array $stellenIds): array
    {
        if ([] === $stellenIds) {
            return [];
        }

        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->createQueryBuilder('si')
            ->addSelect('v')
            ->leftJoin('si.verlauf', 'v')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('IDENTITY(si.stelle) IN (:stellen)')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('stellen', $stellenIds)
            ->getQuery()
            ->getResult();

        $nachStelle = [];
        foreach ($sichtungen as $sichtung) {
            $nachStelle[(int) $sichtung->getStelle()->getId()] = $sichtung;
        }

        return $nachStelle;
    }

    /**
     * Ein Treffer des Jobsuchenden; null, wenn es die Sichtung nicht gibt, sie einem anderen gehört oder kein
     * Treffer ist.
     */
    public function trefferDes(int $id, Jobsuchender $jobsuchender): ?Sichtung
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender, 'istTreffer' => true]);
    }

    /**
     * Die Treffer des Jobsuchenden nach den Filtern der Trefferliste, neueste zuerst (Treffer seit, bei
     * Gleichstand die zuletzt angelegte Sichtung), samt Stelle, Orten und Anzeigen.
     *
     * @return array{list<Sichtung>, int} Treffer dieser Seite und Zahl aller Treffer
     */
    public function trefferliste(Jobsuchender $jobsuchender, Trefferfilter $filter, int $anzahl, int $ab): array
    {
        // Das Suchprofil steckt in der JSON-Spalte bestandene_suchprofile; dafür gibt es in DQL keinen Operator.
        $bedingungen = ['si.jobsuchender_id = :jobsuchender', 'si.ist_treffer = true'];
        $parameter = ['jobsuchender' => $jobsuchender->getId()];
        $typen = [];

        if (null !== $filter->suchprofilId) {
            $bedingungen[] = 'si.bestandene_suchprofile::jsonb @> jsonb_build_array(CAST(:suchprofil AS INT))';
            $parameter['suchprofil'] = $filter->suchprofilId;
        }
        if (null !== $filter->stand) {
            $bedingungen[] = 'si.bewerbungsstand = :stand';
            $parameter['stand'] = $filter->stand->value;
        }
        if (null !== $filter->arbeitsmodell) {
            $bedingungen[] = 'st.arbeitsmodell = :arbeitsmodell';
            $parameter['arbeitsmodell'] = $filter->arbeitsmodell->value;
        }
        if (!$filter->nichtMehrAusgeschriebeneEinblenden) {
            $bedingungen[] = 'NOT (st.nicht_mehr_ausgeschrieben_seit IS NOT NULL AND si.bewerbungsstand IN (:ausblendbar))';
            $parameter['ausblendbar'] = [Bewerbungsstand::Neu->value, Bewerbungsstand::Interessant->value];
            $typen['ausblendbar'] = ArrayParameterType::STRING;
        }

        $von = 'FROM sichtung si JOIN stelle st ON st.id = si.stelle_id WHERE '.implode(' AND ', $bedingungen);
        $verbindung = $this->getEntityManager()->getConnection();

        /** @var int|string $gesamt */
        $gesamt = $verbindung->fetchOne('SELECT COUNT(*) '.$von, $parameter, $typen);
        /** @var list<int|string> $gefunden */
        $gefunden = $verbindung->fetchFirstColumn(
            \sprintf('SELECT si.id %s ORDER BY si.treffer_seit DESC, si.id DESC LIMIT %d OFFSET %d', $von, $anzahl, $ab),
            $parameter,
            $typen,
        );
        $gesamt = (int) $gesamt;
        $ids = array_map(static fn (int|string $id): int => (int) $id, $gefunden);

        if ([] === $ids) {
            return [[], $gesamt];
        }

        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->createQueryBuilder('si')
            ->addSelect('st', 'o', 'a')
            ->join('si.stelle', 'st')
            ->leftJoin('st.orte', 'o')
            ->leftJoin('st.anzeigen', 'a')
            ->andWhere('si.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $nachId = [];
        foreach ($sichtungen as $sichtung) {
            $nachId[(int) $sichtung->getId()] = $sichtung;
        }

        return [array_values(array_filter(array_map(static fn (int $id): ?Sichtung => $nachId[$id] ?? null, $ids))), $gesamt];
    }
}
