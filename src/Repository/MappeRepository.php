<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\Mappe;
use App\Entity\Sichtung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Festgehaltene Downloads der Bewerbungsmappe (#217).
 *
 * @extends ServiceEntityRepository<Mappe>
 */
class MappeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Mappe::class);
    }

    /**
     * Die Mappen eines Treffers, neueste zuerst.
     *
     * @return list<Mappe>
     */
    public function vonSichtung(Sichtung $sichtung): array
    {
        /** @var list<Mappe> $mappen */
        $mappen = $this->createQueryBuilder('m')
            ->where('m.sichtung = :sichtung')
            ->setParameter('sichtung', $sichtung)
            ->orderBy('m.heruntergeladenAm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $mappen;
    }

    /**
     * Setzt in allen Mappen des Jobsuchenden die `dokument_id` des gelöschten Dokuments auf null (Konzept § 5); Art,
     * Name und Prüfsumme bleiben, damit der Eintrag lesbar bleibt. Läuft in der Transaktion, die das Dokument löscht.
     */
    public function dokumentGeloescht(Jobsuchender $jobsuchender, int $dokumentId): void
    {
        $verbindung = $this->getEntityManager()->getConnection();
        $zeilen = $verbindung->fetchAllAssociative(
            "SELECT m.id, m.dokumente FROM mappe m JOIN sichtung s ON s.id = m.sichtung_id
             WHERE s.jobsuchender_id = :jobsuchender
               AND EXISTS (SELECT 1 FROM json_array_elements(m.dokumente) e WHERE e->>'dokument_id' = :dokument)
             FOR UPDATE OF m",
            ['jobsuchender' => $jobsuchender->getId(), 'dokument' => (string) $dokumentId],
        );
        foreach ($zeilen as $zeile) {
            \assert(\is_string($zeile['dokumente']));
            $dokumente = json_decode($zeile['dokumente'], true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($dokumente));
            $dokumente = array_map(static function (mixed $eintrag) use ($dokumentId): mixed {
                if (\is_array($eintrag) && $dokumentId === ($eintrag['dokument_id'] ?? null)) {
                    $eintrag['dokument_id'] = null;
                }

                return $eintrag;
            }, $dokumente);
            $verbindung->executeStatement('UPDATE mappe SET dokumente = :dokumente WHERE id = :id', ['dokumente' => $dokumente, 'id' => $zeile['id']], ['dokumente' => Types::JSON]);
        }
    }
}
