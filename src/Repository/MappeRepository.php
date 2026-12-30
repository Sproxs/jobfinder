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
     * Setzt in allen Mappen des Jobsuchenden und in jeder Mail, die mit seinen automatischen Bewerbungen verschickt wurde
     * (#303, `verschickte_mail`), die `dokument_id` des gelöschten Dokuments auf null (Konzept § 5); Art, Name und
     * Prüfsumme bleiben, damit der Eintrag lesbar bleibt. Läuft in der Transaktion, die das Dokument löscht.
     */
    public function dokumentGeloescht(Jobsuchender $jobsuchender, int $dokumentId): void
    {
        $this->dokumentInTabelleGeloescht($jobsuchender, $dokumentId, 'mappe', 'JOIN sichtung s ON s.id = t.sichtung_id');
        $this->dokumentInTabelleGeloescht($jobsuchender, $dokumentId, 'verschickte_mail', 'JOIN automatische_bewerbung b ON b.id = t.automatische_bewerbung_id JOIN sichtung s ON s.id = b.sichtung_id');
    }

    /**
     * @param 'mappe'|'verschickte_mail' $tabelle mit der Spalte `dokumente`, einer JSON-Liste von Einträgen wie in Mappe
     * @param string                     $joins   führt von `t` zur Sichtung `s`
     */
    private function dokumentInTabelleGeloescht(Jobsuchender $jobsuchender, int $dokumentId, string $tabelle, string $joins): void
    {
        $verbindung = $this->getEntityManager()->getConnection();
        $zeilen = $verbindung->fetchAllAssociative(
            "SELECT t.id, t.dokumente FROM {$tabelle} t {$joins}
             WHERE s.jobsuchender_id = :jobsuchender
               AND EXISTS (SELECT 1 FROM json_array_elements(t.dokumente) e WHERE e->>'dokument_id' = :dokument)
             FOR UPDATE OF t",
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
            $verbindung->executeStatement("UPDATE {$tabelle} SET dokumente = :dokumente WHERE id = :id", ['dokumente' => $dokumente, 'id' => $zeile['id']], ['dokumente' => Types::JSON]);
        }
    }
}
