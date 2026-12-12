<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuellenLauf>
 */
class QuellenLaufRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuellenLauf::class);
    }

    /**
     * Die zuletzt gestarteten Läufe, neueste zuerst.
     *
     * @return list<QuellenLauf>
     */
    public function letzte(int $anzahl): array
    {
        /** @var list<QuellenLauf> $laeufe */
        $laeufe = $this->createQueryBuilder('l')
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($anzahl)
            ->getQuery()
            ->getResult();

        return $laeufe;
    }

    /**
     * Die zuletzt gestarteten Läufe einer Quelle zu den angegebenen Abfragen, neueste zuerst. Läufe anderer Abfragen
     * und Läufe ohne Abfrage kommen nicht vor.
     *
     * @param list<string> $abfrageSchluessel z. B. BaAbfrage::schluessel()
     *
     * @return list<QuellenLauf>
     */
    public function letzteDerAbfragen(string $quelle, array $abfrageSchluessel, int $anzahl): array
    {
        if ([] === $abfrageSchluessel) {
            return [];
        }

        /** @var list<QuellenLauf> $laeufe */
        $laeufe = $this->createQueryBuilder('l')
            ->where('l.quelle = :quelle')
            ->andWhere('l.abfrageSchluessel IN (:schluessel)')
            ->setParameter('quelle', $quelle)
            ->setParameter('schluessel', $abfrageSchluessel)
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($anzahl)
            ->getQuery()
            ->getResult();

        return $laeufe;
    }

    /**
     * Der zuletzt gestartete abgeschlossene Lauf ohne Fehler zu einer Abfrage. Unvollständig (Seitenlimit,
     * 10.000er-Grenze) darf er sein; offene und abgebrochene Läufe zählen nicht.
     */
    public function letzterErfolgreicher(string $quelle, QuellenLaufArt $art, string $abfrageSchluessel): ?QuellenLauf
    {
        /** @var QuellenLauf|null $lauf */
        $lauf = $this->createQueryBuilder('l')
            ->where('l.quelle = :quelle')
            ->andWhere('l.art = :art')
            ->andWhere('l.abfrageSchluessel = :schluessel')
            ->andWhere('l.beendet IS NOT NULL')
            ->andWhere('l.fehler IS NULL')
            ->setParameter('quelle', $quelle)
            ->setParameter('art', $art)
            ->setParameter('schluessel', $abfrageSchluessel)
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $lauf;
    }
}
