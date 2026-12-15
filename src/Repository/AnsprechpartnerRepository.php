<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Ansprechpartner;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Ansprechpartner an Treffern (#213, Konzept § 4.11).
 *
 * @extends ServiceEntityRepository<Ansprechpartner>
 */
class AnsprechpartnerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ansprechpartner::class);
    }

    /**
     * Die Ansprechpartner eines Treffers in der Reihenfolge des Anlegens (nach dem Namen sortieren ginge nur nach dem
     * Entschlüsseln).
     *
     * @return list<Ansprechpartner>
     */
    public function vonSichtung(Sichtung $sichtung): array
    {
        /** @var list<Ansprechpartner> $alle */
        $alle = $this->findBy(['sichtung' => $sichtung], ['id' => 'ASC']);

        return $alle;
    }

    /**
     * Ein Ansprechpartner dieses Treffers; null, wenn es ihn nicht gibt oder er zu einem anderen Treffer gehört.
     */
    public function vonSichtungMitId(Sichtung $sichtung, int $id): ?Ansprechpartner
    {
        return $this->findOneBy(['id' => $id, 'sichtung' => $sichtung]);
    }
}
