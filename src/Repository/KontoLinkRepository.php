<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KontoLink>
 */
class KontoLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KontoLink::class);
    }

    public function findeMitToken(string $token, KontoLinkZweck $zweck): ?KontoLink
    {
        if ('' === $token) {
            return null;
        }

        return $this->findOneBy(['tokenHash' => KontoLink::hashFuer($token), 'zweck' => $zweck]);
    }

    /**
     * Der zuletzt ausgestellte Link, der noch nicht eingelöst und noch nicht abgelaufen ist.
     */
    public function neuesterGueltiger(Jobsuchender $jobsuchender, KontoLinkZweck $zweck, \DateTimeImmutable $jetzt): ?KontoLink
    {
        /** @var KontoLink|null $link */
        $link = $this->createQueryBuilder('l')
            ->where('l.jobsuchender = :jobsuchender')
            ->andWhere('l.zweck = :zweck')
            ->andWhere('l.eingeloestAm IS NULL')
            ->andWhere('l.gueltigBis > :jetzt')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('zweck', $zweck)
            ->setParameter('jetzt', $jetzt)
            ->orderBy('l.erstelltAm', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $link;
    }

    /**
     * Löscht alle Links des Jobsuchenden zu diesem Zweck; ein neuer Link macht ältere so ungültig.
     */
    public function loeschen(Jobsuchender $jobsuchender, KontoLinkZweck $zweck): void
    {
        $this->createQueryBuilder('l')
            ->delete()
            ->where('l.jobsuchender = :jobsuchender')
            ->andWhere('l.zweck = :zweck')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('zweck', $zweck)
            ->getQuery()
            ->execute();
    }
}
