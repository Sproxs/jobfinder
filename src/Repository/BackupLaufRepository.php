<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BackupLauf;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BackupLauf>
 */
class BackupLaufRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BackupLauf::class);
    }

    /**
     * Die zuletzt gestartete Sicherung, egal ob erfolgreich.
     */
    public function letzter(): ?BackupLauf
    {
        return $this->findOneBy([], ['gestartet' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * Die zuletzt gestartete erfolgreiche Sicherung. Gespeichert wird ein BackupLauf erst, wenn er
     * beendet ist; erfolgreich heißt also: ohne Fehler.
     */
    public function letzterErfolgreicher(): ?BackupLauf
    {
        return $this->findOneBy(['fehler' => null], ['gestartet' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * Die zuletzt gestartete Sicherung, nach der ein Upload nach Google Drive versucht wurde,
     * egal ob er geklappt hat.
     */
    public function letzterDriveVersuch(): ?BackupLauf
    {
        /** @var BackupLauf|null $lauf */
        $lauf = $this->createQueryBuilder('b')
            ->where('b.driveHochgeladen IS NOT NULL OR b.driveFehler IS NOT NULL')
            ->orderBy('b.gestartet', 'DESC')
            ->addOrderBy('b.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $lauf;
    }

    /**
     * Die Sicherung mit dem letzten erfolgreichen Upload nach Google Drive.
     */
    public function letzterDriveUpload(): ?BackupLauf
    {
        /** @var BackupLauf|null $lauf */
        $lauf = $this->createQueryBuilder('b')
            ->where('b.driveHochgeladen IS NOT NULL')
            ->orderBy('b.driveHochgeladen', 'DESC')
            ->addOrderBy('b.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $lauf;
    }
}
