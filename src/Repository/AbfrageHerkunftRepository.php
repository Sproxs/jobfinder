<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AbfrageHerkunft;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AbfrageHerkunft>
 */
class AbfrageHerkunftRepository extends ServiceEntityRepository
{
    /** Zeilen pro INSERT, damit die Parameterliste nicht beliebig lang wird (3 Parameter pro Zeile) */
    private const int BLOCK = 1000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AbfrageHerkunft::class);
    }

    /**
     * Merkt sich, aus den Suchprofilen welcher Jobsuchenden die Abfragen stammen. Schon bekannte Paare bleiben,
     * wie sie sind; es wird nichts entfernt.
     *
     * @param array<string, list<int>> $jobsuchendeNachSchluessel Abfrage-Schlüssel => IDs der Jobsuchenden
     */
    public function merken(string $quelle, array $jobsuchendeNachSchluessel): void
    {
        $paare = [];
        foreach ($jobsuchendeNachSchluessel as $schluessel => $ids) {
            foreach (array_unique($ids) as $id) {
                $paare[] = [$id, (string) $schluessel];
            }
        }

        $verbindung = $this->getEntityManager()->getConnection();
        foreach (array_chunk($paare, self::BLOCK) as $block) {
            $werte = [];
            $parameter = [];
            $typen = [];
            foreach ($block as [$id, $schluessel]) {
                $werte[] = '(?, ?, ?)';
                array_push($parameter, $id, $quelle, $schluessel);
                array_push($typen, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING);
            }

            $verbindung->executeStatement(
                'INSERT INTO abfrage_herkunft (jobsuchender_id, quelle, abfrage_schluessel) VALUES '
                .implode(', ', $werte)
                .' ON CONFLICT (jobsuchender_id, quelle, abfrage_schluessel) DO NOTHING',
                $parameter,
                $typen,
            );
        }
    }

    /**
     * Die Abfrage-Schlüssel einer Quelle, getrennt nach Herkunft: aus Konten, deren Löschung bis $grenze beantragt
     * wurde (die die endgültige Löschung jetzt entfernt), und aus allen übrigen Konten. Ein Schlüssel kann in
     * beiden Listen stehen.
     *
     * @return array{faellig: list<string>, bleibend: list<string>}
     */
    public function schluesselNachLoeschung(string $quelle, \DateTimeImmutable $grenze): array
    {
        $zeilen = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT h.abfrage_schluessel, (j.loeschung_beantragt_am IS NOT NULL AND j.loeschung_beantragt_am <= :grenze) AS faellig
             FROM abfrage_herkunft h JOIN jobsuchender j ON j.id = h.jobsuchender_id
             WHERE h.quelle = :quelle
             ORDER BY h.abfrage_schluessel',
            ['quelle' => $quelle, 'grenze' => $grenze],
            ['grenze' => Types::DATETIME_IMMUTABLE],
        );

        $ergebnis = ['faellig' => [], 'bleibend' => []];
        foreach ($zeilen as $zeile) {
            $schluessel = $zeile['abfrage_schluessel'];
            \assert(\is_string($schluessel));
            $ergebnis[true === $zeile['faellig'] ? 'faellig' : 'bleibend'][] = $schluessel;
        }

        return $ergebnis;
    }
}
