<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Jobsuchender;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Entfernt die Sessions eines Kontos aus der Tabelle `sessions` (#139, Konzept § 4.1 „Konto löschen“).
 *
 * Jede angemeldete Session enthält das Token der Firewall `main` und darin den serialisierten Jobsuchenden
 * (Jobsuchender::__serialize: alle Felder außer Passwort und API-Key, also auch E-Mail und Wohnort). Eine eigene
 * Spalte mit dem Konto hat die Tabelle des PdoSessionHandlers nicht; erkannt wird die Session deshalb an der ID
 * des Jobsuchenden in diesen Daten, so wie PHP sie serialisiert: `"\0App\Entity\Jobsuchender\0id";i:<id>;`.
 * Das Semikolon am Ende trennt die ID 1 von 12.
 */
final readonly class SessionsEinesKontos
{
    public function __construct(
        private Connection $verbindung,
    ) {
    }

    /**
     * @param list<int> $jobsuchenderIds
     *
     * @return int Zahl der gelöschten Sessions
     */
    public function loeschen(array $jobsuchenderIds): int
    {
        $geloescht = 0;
        foreach ($jobsuchenderIds as $id) {
            $geloescht += (int) $this->verbindung->executeStatement(
                'DELETE FROM sessions WHERE position(:muster IN sess_data) > 0',
                ['muster' => self::muster($id)],
                ['muster' => ParameterType::BINARY],
            );
        }

        return $geloescht;
    }

    private static function muster(int $id): string
    {
        return \sprintf('"%1$s%2$s%1$sid";i:%3$d;', "\0", Jobsuchender::class, $id);
    }
}
