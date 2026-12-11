<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\DatenbankdumpFehlgeschlagen;
use App\Service\Backup\PostgresDatenbankdump;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Der echte Lauf von pg_dump/pg_restore wird im Docker-Smoke-Test der CI geprüft
 * (dort passt die Version von pg_dump zum Server).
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
