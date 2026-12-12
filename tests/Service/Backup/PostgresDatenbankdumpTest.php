<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\DatenbankdumpFehlgeschlagen;
use App\Service\Backup\PostgresDatenbankdump;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Befehle und Zugangsdaten. Den echten Lauf von pg_dump, pg_restore und psql prüfen
 * PostgresWiederherstellungTest und der Docker-Smoke-Test der CI.
 */
final class PostgresDatenbankdumpTest extends KernelTestCase
{
    public function testZugangsdatenKommenAusDerVerbindung(): void
    {
        [$datenbank, $umgebung] = PostgresDatenbankdump::verbindungsdaten([
            'host' => 'db',
            'port' => 5432,
            'user' => 'jobfinder',
            'password' => 'geheim',
            'dbname' => 'jobfinder',
            'serverVersion' => '18',
        ]);

        self::assertSame('jobfinder', $datenbank);
        self::assertSame(['PGHOST' => 'db', 'PGPORT' => '5432', 'PGUSER' => 'jobfinder', 'PGPASSWORD' => 'geheim'], $umgebung);
    }

    public function testDieSicherungLaesstDieDatenDerSessionsWeg(): void
    {
        // Session-IDs sind 14 Tage gültige Anmeldungen (#141): Ein Backup enthält nur die
        // leere Tabelle, eine Wiederherstellung belebt keine alten Sessions.
        $befehl = PostgresDatenbankdump::sicherungsbefehl('/backups/jobfinder.dump', 'jobfinder');

        self::assertSame('pg_dump', $befehl[0]);
        self::assertContains('--exclude-table-data=sessions', $befehl);
        self::assertContains('--format=custom', $befehl);
        self::assertContains('--file=/backups/jobfinder.dump', $befehl);
        self::assertContains('--dbname=jobfinder', $befehl);
        self::assertNotContains('--exclude-table=sessions', $befehl, 'Die Tabelle selbst muss im Dump bleiben.');
    }

    public function testPsqlBekommtNurNachVollstaendigemPgRestoreEinCommit(): void
    {
        // Ohne COMMIT rollt PostgreSQL beim Ende von psql alles zurück, auch das Entfernen (#158)
        $erfolgreich = new Process(['sh', '-c', 'printf "SELECT 1;\n"']);
        $erfolgreich->start();
        $skript = implode('', iterator_to_array(PostgresDatenbankdump::skript($erfolgreich), false));

        self::assertStringStartsWith("BEGIN;\n".PostgresDatenbankdump::ALLES_ENTFERNEN.";\n", $skript);
        self::assertStringContainsString('SELECT 1;', $skript);
        self::assertStringEndsWith("\nCOMMIT;\n", $skript);

        $abgebrochen = new Process(['sh', '-c', 'printf "SELECT 1;\n"; exit 1']);
        $abgebrochen->start();
        $skript = implode('', iterator_to_array(PostgresDatenbankdump::skript($abgebrochen), false));

        self::assertStringContainsString('SELECT 1;', $skript);
        self::assertStringNotContainsString('COMMIT', $skript);
    }

    public function testFehlendeAngabenBleibenWeg(): void
    {
        [, $umgebung] = PostgresDatenbankdump::verbindungsdaten(['dbname' => 'jobfinder', 'host' => null]);

        self::assertSame([], $umgebung);
    }

    public function testOhneDatenbanknamenGehtEsNicht(): void
    {
        $this->expectException(DatenbankdumpFehlgeschlagen::class);

        PostgresDatenbankdump::verbindungsdaten(['host' => 'db']);
    }

    public function testDieDoctrineVerbindungLiefertDieTestdatenbank(): void
    {
        self::bootKernel();

        [$datenbank, $umgebung] = PostgresDatenbankdump::verbindungsdaten(self::getContainer()->get(Connection::class)->getParams());

        // Unter ParaTest hat jeder Prozess eine eigene Testdatenbank mit TEST_TOKEN als Suffix (doctrine.yaml)
        self::assertStringEndsWith('_test'.(getenv('TEST_TOKEN') ?: ''), $datenbank);
        self::assertArrayHasKey('PGHOST', $umgebung);
        self::assertArrayHasKey('PGUSER', $umgebung);
        self::assertArrayHasKey('PGPASSWORD', $umgebung);
    }
}
