<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AbfrageAnzeige;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AbfrageAnzeige>
 */
class AbfrageAnzeigeRepository extends ServiceEntityRepository
{
    /** Zeilen pro INSERT, damit die Parameterliste nicht beliebig lang wird (4 Parameter pro Zeile) */
    private const int BLOCK = 1000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AbfrageAnzeige::class);
    }

    /**
     * Merkt sich, dass ein Lauf der Abfrage diese Anzeigen gefunden hat: Neue Zuordnungen bekommen $am als
     * ersten und letzten Fund, bestehende nur als letzten.
     *
     * @param list<int> $anzeigeIds
     */
    public function merken(string $abfrageSchluessel, array $anzeigeIds, \DateTimeImmutable $am): void
    {
        $verbindung = $this->getEntityManager()->getConnection();
        $zeitpunkt = $am->format('Y-m-d H:i:s');

        foreach (array_chunk(array_values(array_unique($anzeigeIds)), self::BLOCK) as $block) {
            $werte = [];
            $parameter = [];
            $typen = [];
            foreach ($block as $anzeigeId) {
                $werte[] = '(?, ?, ?, ?)';
                array_push($parameter, $abfrageSchluessel, $anzeigeId, $zeitpunkt, $zeitpunkt);
                array_push($typen, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING);
            }

            $verbindung->executeStatement(
                'INSERT INTO abfrage_anzeige (abfrage_schluessel, anzeige_id, erstmals_gefunden, zuletzt_gefunden) VALUES '
                .implode(', ', $werte)
                .' ON CONFLICT (abfrage_schluessel, anzeige_id) DO UPDATE SET zuletzt_gefunden = EXCLUDED.zuletzt_gefunden',
                $parameter,
                $typen,
            );
        }
    }
}
