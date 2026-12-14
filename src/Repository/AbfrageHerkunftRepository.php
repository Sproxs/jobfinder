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
     * Die gemerkten Abfrage-Schlüssel einer Quelle je Konto, für die endgültige Löschung: Sie liest sie vor dem
     * Löschen, weil die Herkunft mit dem Konto verschwindet, und teilt sie danach nach den gelöschten Konten auf.
     *
     * @return list<array{schluessel: string, jobsuchenderId: int}>
     */
    public function schluesselJeKonto(string $quelle): array
    {
        $zeilen = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT h.abfrage_schluessel, h.jobsuchender_id FROM abfrage_herkunft h WHERE h.quelle = :quelle ORDER BY h.abfrage_schluessel, h.jobsuchender_id',
            ['quelle' => $quelle],
        );

        $ergebnis = [];
        foreach ($zeilen as $zeile) {
            $schluessel = $zeile['abfrage_schluessel'];
            $id = $zeile['jobsuchender_id'];
            \assert(\is_string($schluessel) && (\is_int($id) || \is_string($id)));
            $ergebnis[] = ['schluessel' => $schluessel, 'jobsuchenderId' => (int) $id];
        }

        return $ergebnis;
    }
}
