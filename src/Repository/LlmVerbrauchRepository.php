<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LlmVerbrauch>
 */
class LlmVerbrauchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LlmVerbrauch::class);
    }

    /**
     * Speichert den Eintrag sofort, damit er auch zählt, wenn der Aufrufer danach scheitert.
     */
    public function protokollieren(LlmVerbrauch $verbrauch): void
    {
        $this->getEntityManager()->persist($verbrauch);
        $this->getEntityManager()->flush();
    }

    /**
     * Zahl der Calls des Jobsuchenden ab $seit (für sein Tageslimit); mit $herkunft nur die über diesen Key (ADR 0008),
     * mit $nurZwecke nur diese Zwecke, ohne die in $ohneZwecke. Wegen aufgebrauchtem Guthaben abgelehnte Calls zählen
     * nicht (#285).
     *
     * @param list<LlmZweck>|null $nurZwecke  null = alle
     * @param list<LlmZweck>      $ohneZwecke
     */
    public function anzahlSeit(\DateTimeImmutable $seit, Jobsuchender $jobsuchender, ?LlmKeyHerkunft $herkunft = null, ?array $nurZwecke = null, array $ohneZwecke = []): int
    {
        $abfrage = $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->where('v.am >= :seit')
            ->andWhere('v.jobsuchender = :jobsuchender')
            ->andWhere('v.wegenGuthabenAbgelehnt = false')
            ->setParameter('seit', $seit)
            ->setParameter('jobsuchender', $jobsuchender->getId());
        if (null !== $herkunft) {
            $abfrage->andWhere('v.keyHerkunft = :herkunft')->setParameter('herkunft', $herkunft->value);
        }
        if (null !== $nurZwecke) {
            $abfrage->andWhere('v.zweck IN (:nurZwecke)')->setParameter('nurZwecke', array_map(static fn (LlmZweck $z): string => $z->value, $nurZwecke));
        }
        if ([] !== $ohneZwecke) {
            $abfrage->andWhere('v.zweck NOT IN (:ohneZwecke)')->setParameter('ohneZwecke', array_map(static fn (LlmZweck $z): string => $z->value, $ohneZwecke));
        }

        return (int) $abfrage->getQuery()->getSingleScalarResult();
    }

    /**
     * Ob der letzte Call ab $seit über den Key von $keyInhaber wegen aufgebrauchtem Guthaben abgelehnt wurde (#285):
     * seine eigenen Calls mit eigenem Key und die Calls anderer über die KI-Freigabe mit seinem Key. Ohne Call false.
     */
    public function letzterCallUeberKeyWegenGuthabenAbgelehnt(Jobsuchender $keyInhaber, \DateTimeImmutable $seit): bool
    {
        /** @var list<array{wegenGuthabenAbgelehnt: bool}> $zeilen */
        $zeilen = $this->createQueryBuilder('v')
            ->select('v.wegenGuthabenAbgelehnt AS wegenGuthabenAbgelehnt')
            ->where('v.am >= :seit')
            ->andWhere('((v.jobsuchender = :keyInhaber AND v.keyHerkunft = :eigener) OR v.keyAdmin = :keyInhaber)')
            ->setParameter('seit', $seit)
            ->setParameter('keyInhaber', $keyInhaber->getId())
            ->setParameter('eigener', LlmKeyHerkunft::Eigener->value)
            ->orderBy('v.am', 'DESC')
            ->addOrderBy('v.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();

        return [] !== $zeilen && true === $zeilen[0]['wegenGuthabenAbgelehnt'];
    }

    /**
     * Zahl der Calls ab $seit je Jobsuchendem, alle Zwecke (Kontenliste des Admins, #195); mit $herkunft nur die über
     * diesen Key (#196), mit $nurZwecke nur diese Zwecke, ohne die in $ohneZwecke (#288). Jobsuchende ohne Call fehlen.
     *
     * @param list<LlmZweck>|null $nurZwecke  null = alle
     * @param list<LlmZweck>      $ohneZwecke
     *
     * @return array<int, int> ID des Jobsuchenden → Calls
     */
    public function anzahlJeJobsuchendemSeit(\DateTimeImmutable $seit, ?LlmKeyHerkunft $herkunft = null, ?array $nurZwecke = null, array $ohneZwecke = []): array
    {
        $abfrage = $this->createQueryBuilder('v')
            ->select('IDENTITY(v.jobsuchender) AS id', 'COUNT(v.id) AS calls')
            ->where('v.am >= :seit')
            ->setParameter('seit', $seit)
            ->groupBy('v.jobsuchender');
        if (null !== $herkunft) {
            $abfrage->andWhere('v.keyHerkunft = :herkunft')->setParameter('herkunft', $herkunft->value);
        }
        if (null !== $nurZwecke) {
            $abfrage->andWhere('v.zweck IN (:nurZwecke)')->setParameter('nurZwecke', array_map(static fn (LlmZweck $z): string => $z->value, $nurZwecke));
        }
        if ([] !== $ohneZwecke) {
            $abfrage->andWhere('v.zweck NOT IN (:ohneZwecke)')->setParameter('ohneZwecke', array_map(static fn (LlmZweck $z): string => $z->value, $ohneZwecke));
        }
        /** @var list<array{id: int|string, calls: int|string}> $zeilen */
        $zeilen = $abfrage->getQuery()->getArrayResult();

        $anzahl = [];
        foreach ($zeilen as $zeile) {
            $anzahl[(int) $zeile['id']] = (int) $zeile['calls'];
        }

        return $anzahl;
    }

    /**
     * Calls und Tokens aller Jobsuchenden ab $seit über die Keys von Admins (KI-Freigabe, Statusseite).
     *
     * @return array{calls: int, inputTokens: int, outputTokens: int}
     */
    public function summeUeberAdminsSeit(\DateTimeImmutable $seit): array
    {
        /** @var array{calls: int|string, inputTokens: int|string|null, outputTokens: int|string|null} $zeile */
        $zeile = $this->createQueryBuilder('v')
            ->select('COUNT(v.id) AS calls', 'SUM(v.inputTokens) AS inputTokens', 'SUM(v.outputTokens) AS outputTokens')
            ->where('v.am >= :seit')
            ->andWhere('v.keyHerkunft = :herkunft')
            ->setParameter('seit', $seit)
            ->setParameter('herkunft', LlmKeyHerkunft::Admin->value)
            ->getQuery()
            ->getSingleResult();

        return ['calls' => (int) $zeile['calls'], 'inputTokens' => (int) $zeile['inputTokens'], 'outputTokens' => (int) $zeile['outputTokens']];
    }

    /**
     * Calls und Tokens ab $seit je Zweck und Modell, so wie das Modell an jedem Call protokolliert ist: ohne
     * $jobsuchender die Summen aller Jobsuchenden (Statusseite), sonst nur die dieses Jobsuchenden (Übersicht zum
     * eigenen Konto, ADR 0007, E4).
     *
     * Wegen aufgebrauchtem Guthaben abgelehnte Calls zählen in `calls` mit und stehen zusätzlich in `abgelehnt` (#285).
     *
     * @return array<string, array<string, array{calls: int, inputTokens: int, outputTokens: int, abgelehnt: int}>> Wert von LlmZweck → Modell → Summen
     */
    public function summenJeZweckUndModellSeit(\DateTimeImmutable $seit, ?Jobsuchender $jobsuchender = null): array
    {
        $abfrage = $this->createQueryBuilder('v')
            ->select('v.zweck AS zweck', 'v.modell AS modell', 'COUNT(v.id) AS calls', 'SUM(v.inputTokens) AS inputTokens', 'SUM(v.outputTokens) AS outputTokens', 'SUM(CASE WHEN v.wegenGuthabenAbgelehnt = true THEN 1 ELSE 0 END) AS abgelehnt')
            ->where('v.am >= :seit')
            ->setParameter('seit', $seit)
            ->groupBy('v.zweck', 'v.modell');
        if (null !== $jobsuchender) {
            $abfrage->andWhere('v.jobsuchender = :jobsuchender')->setParameter('jobsuchender', $jobsuchender->getId());
        }

        /** @var list<array{zweck: LlmZweck, modell: string, calls: int|string, inputTokens: int|string|null, outputTokens: int|string|null, abgelehnt: int|string|null}> $zeilen */
        $zeilen = $abfrage->getQuery()->getArrayResult();

        $summen = [];
        foreach ($zeilen as $zeile) {
            $summen[$zeile['zweck']->value][$zeile['modell']] = [
                'calls' => (int) $zeile['calls'],
                'inputTokens' => (int) $zeile['inputTokens'],
                'outputTokens' => (int) $zeile['outputTokens'],
                'abgelehnt' => (int) $zeile['abgelehnt'],
            ];
        }

        return $summen;
    }
}
