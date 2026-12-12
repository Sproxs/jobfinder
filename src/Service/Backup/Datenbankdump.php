<?php

declare(strict_types=1);

namespace App\Service\Backup;

/**
 * Sichert die Datenbank in eine Datei und spielt sie wieder ein.
 * Implementierung: PostgresDatenbankdump (pg_dump, pg_restore und psql).
 */
interface Datenbankdump
{
    /**
     * @throws DatenbankdumpFehlgeschlagen
     */
    public function sichern(string $datei): void;

    /**
     * Ersetzt den gesamten Inhalt der Datenbank durch den Stand aus der Datei.
     *
     * @throws DatenbankdumpFehlgeschlagen
     */
    public function wiederherstellen(string $datei): void;
}
