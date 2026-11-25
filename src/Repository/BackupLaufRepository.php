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
     * Die zuletzt gestartete erfolgreiche Sicherung. (Gespeichert wird ein BackupLauf erst, wenn er
     * beendet ist; erfolgreich heißt also: ohne Fehler.)
     */
    public function letzterErfolgreicher(): ?BackupLauf
    {
        return $this->findOneBy(['fehler' => null], ['gestartet' => 'DESC', 'id' => 'DESC']);
    }
}
