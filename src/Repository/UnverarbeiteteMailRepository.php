<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\UnverarbeiteteMail;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Nicht erkannte Mails (Konzept § 4.3, #250).
 *
 * @extends ServiceEntityRepository<UnverarbeiteteMail>
 */
class UnverarbeiteteMailRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UnverarbeiteteMail::class);
    }

    /**
     * Die nicht erkannten Mails eines Jobsuchenden, neueste zuerst.
     *
     * @return list<UnverarbeiteteMail>
     */
    public function vonJobsuchendem(Jobsuchender $jobsuchender): array
    {
        /** @var list<UnverarbeiteteMail> $mails */
        $mails = $this->findBy(['jobsuchender' => $jobsuchender], ['empfangenAm' => 'DESC', 'id' => 'DESC']);

        return $mails;
    }

    /**
     * Die teilweise gelesenen Mails eines Jobsuchenden (#292), die ab $ab empfangen wurden, neueste zuerst.
     *
     * @return list<UnverarbeiteteMail>
     */
    public function teilweiseGeleseneVon(Jobsuchender $jobsuchender, \DateTimeImmutable $ab): array
    {
        /** @var list<UnverarbeiteteMail> $mails */
        $mails = $this->createQueryBuilder('m')
            ->where('m.jobsuchender = :jobsuchender')
            ->andWhere('m.teilweiseGelesen = true')
            ->andWhere('m.empfangenAm >= :ab')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('ab', $ab, Types::DATETIME_IMMUTABLE)
            ->orderBy('m.empfangenAm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $mails;
    }

    /**
     * Eine nicht erkannte Mail dieses Jobsuchenden; null, wenn es sie nicht gibt oder sie einem anderen gehört.
     */
    public function vonJobsuchendemMitId(Jobsuchender $jobsuchender, int $id): ?UnverarbeiteteMail
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender]);
    }

    /**
     * Löscht alle nicht erkannten Mails, die vor $grenze empfangen wurden.
     *
     * @return int Zahl der gelöschten Mails
     */
    public function loescheEmpfangenVor(\DateTimeImmutable $grenze): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM unverarbeitete_mail WHERE empfangen_am < :grenze',
            ['grenze' => $grenze],
            ['grenze' => Types::DATETIME_IMMUTABLE],
        );
    }
}
