<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\Status\Laufzeit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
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
     * Die zuletzt gestarteten Läufe, neueste zuerst, ohne die beendeten Läufe über das Alert-Postfach, die keine Mail
     * fanden und keinen Fehler hatten (#250): Sie kommen alle 30 Minuten und verdrängten sonst die übrigen Quellen.
     *
     * @return list<QuellenLauf>
     */
    public function letzte(int $anzahl): array
    {
        /** @var list<QuellenLauf> $laeufe */
        $laeufe = $this->createQueryBuilder('l')
            ->andWhere('NOT (l.quelle = :postfach AND l.abgerufen = 0 AND l.fehler IS NULL AND l.beendet IS NOT NULL)')
            ->setParameter('postfach', AlertPostfachLauf::QUELLE)
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($anzahl)
            ->getQuery()
            ->getResult();

        return $laeufe;
    }

    /**
     * Löscht die Läufe einer Quelle zu den angegebenen Abfragen. Alle anderen Läufe bleiben, auch die ohne Abfrage.
     *
     * @param list<string> $abfrageSchluessel die Abfragen, deren Läufe verschwinden
     *
     * @return int Zahl der gelöschten Läufe
     */
    public function loescheDerAbfragen(string $quelle, array $abfrageSchluessel): int
    {
        if ([] === $abfrageSchluessel) {
            return 0;
        }

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM quellen_lauf WHERE quelle = :quelle AND abfrage_schluessel IN (:schluessel)',
            ['quelle' => $quelle, 'schluessel' => $abfrageSchluessel],
            ['schluessel' => ArrayParameterType::STRING],
        );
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

    /**
     * Der zuletzt gestartete abgeschlossene Lauf ohne Fehler einer Quelle ohne Abfragen (Arbeitnow, Konzept § 4.3).
     * Unvollständig (Seitenlimit) darf er sein; offene und abgebrochene Läufe zählen nicht.
     */
    public function letzterErfolgreicherOhneAbfrage(string $quelle, QuellenLaufArt $art): ?QuellenLauf
    {
        /** @var QuellenLauf|null $lauf */
        $lauf = $this->createQueryBuilder('l')
            ->where('l.quelle = :quelle')
            ->andWhere('l.art = :art')
            ->andWhere('l.abfrageSchluessel IS NULL')
            ->andWhere('l.beendet IS NOT NULL')
            ->andWhere('l.fehler IS NULL')
            ->setParameter('quelle', $quelle)
            ->setParameter('art', $art)
            ->orderBy('l.gestartet', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $lauf;
    }

    /**
     * Der zuletzt gestartete ganze Lauf einer Quelle: Alle Abfragen eines Laufs tragen denselben Start
     * (BaLauf::starten()). Auch ein Lauf mit offenen Abfragen (läuft noch oder abgebrochen).
     */
    public function letzterLauf(string $quelle, QuellenLaufArt $art): ?Laufzeit
    {
        return $this->lauf($quelle, $art, false);
    }

    /**
     * Die Läufe eines Voll-Abgleichs: BaLauf::starten() gibt allen Abfragen eines Laufs denselben Startzeitpunkt.
     *
     * @return list<QuellenLauf>
     */
    public function desVollAbgleichs(string $quelle, \DateTimeImmutable $gestartet): array
    {
        return $this->findBy(['quelle' => $quelle, 'art' => QuellenLaufArt::VollAbgleich, 'gestartet' => $gestartet], ['id' => 'ASC']);
    }

    /**
     * Der zuletzt gestartete ganze Lauf einer Quelle, dessen Abfragen alle abgeschlossen sind, mit oder ohne Fehler.
     */
    public function letzterAbgeschlossenerLauf(string $quelle, QuellenLaufArt $art): ?Laufzeit
    {
        return $this->lauf($quelle, $art, true);
    }

    private function lauf(string $quelle, QuellenLaufArt $art, bool $nurAbgeschlossen): ?Laufzeit
    {
        $abfrage = $this->createQueryBuilder('l')
            ->select('l.gestartet AS gestartet', 'COUNT(l.id) AS abfragen', 'COUNT(l.beendet) AS beendete', 'MAX(l.beendet) AS beendet')
            ->where('l.quelle = :quelle')
            ->andWhere('l.art = :art')
            ->setParameter('quelle', $quelle)
            ->setParameter('art', $art)
            ->groupBy('l.gestartet')
            ->orderBy('l.gestartet', 'DESC')
            ->setMaxResults(1);
        if ($nurAbgeschlossen) {
            $abfrage->having('COUNT(l.id) = COUNT(l.beendet)');
        }

        $zeile = $abfrage->getQuery()->getOneOrNullResult();
        if (!\is_array($zeile)) {
            return null;
        }

        $gestartet = self::zeitpunkt($zeile['gestartet'] ?? null);
        if (null === $gestartet) {
            return null;
        }

        return new Laufzeit(
            $gestartet,
            is_numeric($zeile['abfragen'] ?? null) ? (int) $zeile['abfragen'] : 0,
            is_numeric($zeile['beendete'] ?? null) ? (int) $zeile['beendete'] : 0,
            self::zeitpunkt($zeile['beendet'] ?? null),
        );
    }

    /**
     * Aggregate wie MAX() liefert Doctrine als Text in der Zeitzone von PHP, Felder als Objekt.
     */
    private static function zeitpunkt(mixed $wert): ?\DateTimeImmutable
    {
        if ($wert instanceof \DateTimeImmutable) {
            return $wert;
        }
        if (!\is_string($wert)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($wert);
        } catch (\Exception) {
            return null;
        }
    }
}
