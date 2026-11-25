<?php

declare(strict_types=1);

namespace App\Service\Backup;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Sichert mit `pg_dump` im komprimierten Custom-Format und spielt mit `pg_restore` zurück.
 * Die Zugangsdaten kommen aus der Doctrine-Verbindung (DATABASE_URL) und gehen als
 * Umgebungsvariablen an die Programme, damit das Passwort nicht in der Prozessliste steht.
 *
 * Braucht pg_dump/pg_restore mindestens in der Version des Servers (im Image: PostgreSQL 18).
 */
final readonly class PostgresDatenbankdump implements Datenbankdump
{
    public const int TIMEOUT_SEKUNDEN = 3600;

    public function __construct(private Connection $verbindung)
    {
    }

    public function sichern(string $datei): void
    {
        [$datenbank, $umgebung] = self::verbindungsdaten($this->verbindung->getParams());

        $this->ausfuehren([
            'pg_dump',
            '--format=custom', // komprimiert, wiederherstellbar mit pg_restore
            '--no-owner',
            '--no-privileges',
            '--file='.$datei,
            '--dbname='.$datenbank,
        ], $umgebung);
    }

    public function wiederherstellen(string $datei): void
    {
        [$datenbank, $umgebung] = self::verbindungsdaten($this->verbindung->getParams());

        $this->ausfuehren([
            'pg_restore',
            '--clean', // vorhandene Tabellen vorher entfernen
            '--if-exists',
            '--no-owner',
            '--no-privileges',
            '--single-transaction', // ganz oder gar nicht
            '--exit-on-error',
            '--dbname='.$datenbank,
            $datei,
        ], $umgebung);
    }

    /**
     * Datenbankname und Umgebungsvariablen (PGHOST, PGPORT, PGUSER, PGPASSWORD) aus den
     * Parametern der Doctrine-Verbindung.
     *
     * @param array<mixed> $parameter
     *
     * @return array{string, array<string, string>}
     */
    public static function verbindungsdaten(array $parameter): array
    {
        $datenbank = $parameter['dbname'] ?? null;
        if (!\is_string($datenbank) || '' === $datenbank) {
            throw new DatenbankdumpFehlgeschlagen('In der Datenbankverbindung fehlt der Datenbankname.');
        }

        $umgebung = [];
        foreach (['host' => 'PGHOST', 'port' => 'PGPORT', 'user' => 'PGUSER', 'password' => 'PGPASSWORD'] as $schluessel => $variable) {
            $wert = $parameter[$schluessel] ?? null;
            if (\is_string($wert) || \is_int($wert)) {
                $umgebung[$variable] = (string) $wert;
            }
        }

        return [$datenbank, $umgebung];
    }

    /**
     * @param list<string>          $befehl
     * @param array<string, string> $umgebung
     */
    private function ausfuehren(array $befehl, array $umgebung): void
    {
        $prozess = new Process($befehl, null, $umgebung, null, self::TIMEOUT_SEKUNDEN);

        try {
            $prozess->run();
        } catch (ProcessException $e) {
            throw new DatenbankdumpFehlgeschlagen(\sprintf('%s: %s', $befehl[0], $e->getMessage()), previous: $e);
        }

        if (!$prozess->isSuccessful()) {
            $ausgabe = trim($prozess->getErrorOutput()."\n".$prozess->getOutput());

            throw new DatenbankdumpFehlgeschlagen('' !== $ausgabe ? $ausgabe : \sprintf('%s endete mit Code %d', $befehl[0], $prozess->getExitCode() ?? -1));
        }
    }
}
