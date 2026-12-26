<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Stelle>
 */
class StelleRepository extends ServiceEntityRepository
{
    /**
     * DQL-Bedingung „für den Jobsuchenden `:jobsuchender` noch ausgeschrieben“ an der Stelle `s` (Konzept § 4.4
     * Punkt 4, B2): eine aktive Anzeige, die nicht privat ist, oder eine eigene aktive private Anzeige.
     */
    private const string NOCH_AUSGESCHRIEBEN = '(s.nichtMehrAusgeschriebenSeit IS NULL OR EXISTS ('
        .'SELECT ea.id FROM '.Anzeige::class.' ea WHERE ea.stelle = s AND ea.hinzugefuegtVon = :jobsuchender AND ea.verschwundenSeit IS NULL))';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Stelle::class);
    }

    /**
     * Die zuletzt gesehene Stelle mit diesem Fingerprint, wenn sie seit `$gesehenSeit` gesehen
     * wurde (Konzept § 4.4 Punkt 2); sonst null. „Zuletzt gesehen“ an der Stelle zählt nur für Anzeigen anderer
     * Quellen als „manuell“ (und das Anlegen der Stelle). Für die manuelle Anzeige eines Jobsuchenden gilt eine
     * Stelle außerdem als gesehen, wenn eine seiner eigenen manuellen Anzeigen an ihr seitdem gesehen wurde;
     * manuelle Anzeigen anderer zählen nie (ADR 0007, E6).
     *
     * @param ?Jobsuchender $hinzugefuegtVon bei einer manuellen Anzeige: wem sie gehört
     */
    public function zuletztGeseheneMitFingerprint(string $fingerprint, \DateTimeImmutable $gesehenSeit, ?Jobsuchender $hinzugefuegtVon = null): ?Stelle
    {
        $abfrage = $this->createQueryBuilder('s')
            ->where('s.fingerprint = :fingerprint')
            ->setParameter('fingerprint', $fingerprint)
            ->setParameter('seit', $gesehenSeit, Types::DATETIME_IMMUTABLE)
            ->orderBy('s.zuletztGesehen', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(1);
        self::gesehenSeit($abfrage, $hinzugefuegtVon);
        $stelle = $abfrage->getQuery()->getOneOrNullResult();

        return $stelle instanceof Stelle ? $stelle : null;
    }

    /**
     * Die Stellen derselben Firma, deren normalisierter Titel mit `$titelanfang` beginnt und die seit `$gesehenSeit`
     * gesehen wurden, wie bei zuletztGeseheneMitFingerprint() (Konzept § 4.4 Punkt 2, abgeschnittene Titel aus Mails,
     * #252). Höchstens `$hoechstens`; mehr braucht die Zuordnung nicht, um „genau eine“ zu erkennen.
     *
     * @param ?Jobsuchender $hinzugefuegtVon bei einer privaten Anzeige: wem sie gehört
     *
     * @return list<Stelle>
     */
    public function mitTitelanfang(string $firmaNormalisiert, string $titelanfang, \DateTimeImmutable $gesehenSeit, ?Jobsuchender $hinzugefuegtVon, int $hoechstens = 2): array
    {
        if ('' === $titelanfang) {
            return [];
        }
        $abfrage = $this->createQueryBuilder('s')
            ->where('s.firmaNormalisiert = :firma')
            ->andWhere('LOCATE(:anfang, s.titelNormalisiert) = 1')
            ->setParameter('firma', $firmaNormalisiert)
            ->setParameter('anfang', $titelanfang)
            ->setParameter('seit', $gesehenSeit, Types::DATETIME_IMMUTABLE)
            ->orderBy('s.id')
            ->setMaxResults($hoechstens);
        self::gesehenSeit($abfrage, $hinzugefuegtVon);

        /** @var list<Stelle> $stellen */
        $stellen = $abfrage->getQuery()->getResult();

        return $stellen;
    }

    /**
     * Bedingung „seit `:seit` gesehen“ an der Stelle `s`; für eine private Anzeige zählen auch die eigenen privaten
     * Anzeigen ihres Jobsuchenden an der Stelle, nie die anderer.
     */
    private static function gesehenSeit(QueryBuilder $abfrage, ?Jobsuchender $hinzugefuegtVon): void
    {
        if (null === $hinzugefuegtVon) {
            $abfrage->andWhere('s.zuletztGesehen >= :seit');

            return;
        }
        $abfrage
            ->andWhere('s.zuletztGesehen >= :seit OR EXISTS ('
                .'SELECT za.id FROM '.Anzeige::class.' za WHERE za.stelle = s AND za.hinzugefuegtVon = :hinzugefuegtVon AND za.zuletztGesehen >= :seit)')
            ->setParameter('hinzugefuegtVon', $hinzugefuegtVon);
    }

    /**
     * Alle Stellen, die für den Jobsuchenden noch ausgeschrieben sind (Testlauf, Konzept § 4.2): ohne die, deren
     * aktive Anzeigen alle manuelle Anzeigen anderer sind (§ 4.5).
     *
     * @return list<int> IDs, aufsteigend
     */
    public function idsNochAusgeschrieben(Jobsuchender $jobsuchender): array
    {
        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->where(self::NOCH_AUSGESCHRIEBEN)
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('s.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Die Stellen mit diesen IDs samt ihren Orten und Anzeigen in einer Abfrage, nach ID. Beides braucht
     * Stelle::fuer(), um die Stelle so zu zeigen, wie ein Jobsuchender sie sieht.
     *
     * @param list<int> $ids
     *
     * @return list<Stelle>
     */
    public function mitOrtenUndAnzeigen(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Stelle> $stellen */
        $stellen = $this->createQueryBuilder('s')
            ->addSelect('o', 'a')
            ->leftJoin('s.orte', 'o')
            ->leftJoin('s.anzeigen', 'a')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('s.id')
            ->getQuery()
            ->getResult();

        return $stellen;
    }

    /**
     * Die Stellen, die neues Sichten für den Jobsuchenden prüft (Konzept § 3, § 4.5): alle Stellen, die für ihn
     * noch ausgeschrieben sind, plus alle seine Treffer ab „Interessant“.
     *
     * @return list<int> IDs, aufsteigend
     */
    public function idsZumNeuenSichten(Jobsuchender $jobsuchender): array
    {
        $treffer = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(Sichtung::class, 'si')
            ->andWhere('si.stelle = s')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->andWhere('si.bewerbungsstand <> :neu');

        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->where(self::NOCH_AUSGESCHRIEBEN)
            ->orWhere(\sprintf('EXISTS (%s)', $treffer->getDQL()))
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('neu', Bewerbungsstand::Neu->value)
            ->orderBy('s.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
