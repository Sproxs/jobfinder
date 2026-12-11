<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Drosselstand in der Tabelle `drosselstand` (Entität Drosselstand), gemeinsam für alle
 * Prozesse. Die Reservierung ist eine einzelne UPDATE-Anweisung: PostgreSQL sperrt dabei die
 * Zeile, gleichzeitige Reservierungen laufen nacheinander und sehen jeweils den neuen Stand.
 *
 * Die Zeitpunkte kommen von der Uhr des aufrufenden Prozesses; alle Container laufen auf
 * demselben Host und teilen dessen Uhr.
 */
#[AsAlias(DrosselSpeicher::class)]
final class DatenbankDrosselSpeicher implements DrosselSpeicher
{
    private const string NAME = 'nominatim';

    public function __construct(
        private readonly Connection $verbindung,
    ) {
    }

    public function reserviere(float $jetzt, float $abstandSekunden, float $spaetestens): ?float
    {
        $this->verbindung->executeStatement(
            'INSERT INTO drosselstand (name, naechste_freigabe) VALUES (:name, 0) ON CONFLICT (name) DO NOTHING',
            ['name' => self::NAME],
        );

        $zeitpunkt = $this->verbindung->fetchOne(
            <<<'SQL'
                UPDATE drosselstand AS d
                SET naechste_freigabe = GREATEST(d.naechste_freigabe, p.jetzt) + p.abstand
                FROM (
                    SELECT CAST(:jetzt AS DOUBLE PRECISION) AS jetzt,
                           CAST(:abstand AS DOUBLE PRECISION) AS abstand,
                           CAST(:spaetestens AS DOUBLE PRECISION) AS spaetestens
                ) AS p
                WHERE d.name = :name AND GREATEST(d.naechste_freigabe, p.jetzt) <= p.spaetestens
                RETURNING d.naechste_freigabe - p.abstand
                SQL,
            [
                'name' => self::NAME,
                'jetzt' => self::zahl($jetzt),
                'abstand' => self::zahl($abstandSekunden),
                'spaetestens' => self::zahl($spaetestens),
            ],
        );

        if (false === $zeitpunkt) {
            return null;
        }
        if (!is_numeric($zeitpunkt)) {
            throw new \UnexpectedValueException('Drosselstand ohne Zahl als Zeitpunkt.');
        }

        // Auf Mikrosekunden runden: die Rechnung in DOUBLE PRECISION hinterlässt Reste.
        return round((float) $zeitpunkt, 6);
    }

    private static function zahl(float $wert): string
    {
        return number_format($wert, 6, '.', '');
    }
}
