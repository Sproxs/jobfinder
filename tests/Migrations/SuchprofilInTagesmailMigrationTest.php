<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261225268000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Häkchen „Treffer in die Tagesmail“ am Suchprofil (#268): Bestehende Suchprofile sind an; die Version vor #268 legt
 * weiter Suchprofile an und ändert sie, ohne die Spalte zu kennen, und bekommt dabei ebenfalls „an“ (Konzept § 4.10).
 * Spielt die Migration in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt wird.
 */
final class SuchprofilInTagesmailMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_suchprofil_in_tagesmail');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_suchprofil_in_tagesmail');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE suchprofil (id INT NOT NULL, name VARCHAR(255) NOT NULL, aktiv BOOLEAN NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('suchprofil', ['id' => 1, 'name' => 'Aktiv', 'aktiv' => true], ['aktiv' => 'boolean']);
        $this->verbindung->insert('suchprofil', ['id' => 2, 'name' => 'Inaktiv', 'aktiv' => false], ['aktiv' => 'boolean']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeSuchprofileSindAn(): void
    {
        $this->migrieren();

        self::assertSame(
            [
                ['id' => 1, 'aktiv' => true, 'in_tagesmail' => true],
                ['id' => 2, 'aktiv' => false, 'in_tagesmail' => true],
            ],
            $this->verbindung->fetchAllAssociative('SELECT id, aktiv, in_tagesmail FROM suchprofil ORDER BY id'),
        );
    }

    public function testDieVersionVorDemTicketLegtWeiterSuchprofileAnUndAendertSie(): void
    {
        $this->migrieren();

        $this->verbindung->insert('suchprofil', ['id' => 3, 'name' => 'Neu', 'aktiv' => true], ['aktiv' => 'boolean']);
        $this->verbindung->executeStatement("UPDATE suchprofil SET name = 'Geändert', aktiv = false WHERE id = 3");

        self::assertTrue($this->verbindung->fetchOne('SELECT in_tagesmail FROM suchprofil WHERE id = 3'));
    }

    public function testRueckwaerts(): void
    {
        $this->migrieren();
        $migration = new Version20261225268000($this->verbindung, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            $this->verbindung->executeStatement($abfrage->getStatement());
        }

        self::assertSame(['id', 'name', 'aktiv'], array_keys($this->verbindung->fetchAssociative('SELECT * FROM suchprofil WHERE id = 1') ?: []));
    }

    private function migrieren(): void
    {
        $migration = new Version20261225268000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
