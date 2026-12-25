<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261225265000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Hinweis bei ausgefallener KI-Bewertung (#265): Bestehende Konten haben danach keinen gemeldeten Ausfall; die Version
 * vor #265 legt weiter Konten an und ändert sie, ohne die neue Spalte zu kennen (Konzept § 4.10). Spielt die Migration
 * in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt wird.
 */
final class BewertungsausfallMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_bewertungsausfall');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_bewertungsausfall');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, tagesmail_eingeschaltet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'anna@example.org', 'tagesmail_eingeschaltet_am' => '2026-12-25 10:00:00']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeKontenHabenKeinenGemeldetenAusfall(): void
    {
        $this->migrieren();

        self::assertSame(
            [['id' => 1, 'bewertungsausfall_gemeldet_am' => null]],
            $this->verbindung->fetchAllAssociative('SELECT id, bewertungsausfall_gemeldet_am FROM jobsuchender ORDER BY id'),
        );
    }

    public function testDieVersionVorDemTicketLegtWeiterKontenAnUndAendertSie(): void
    {
        $this->migrieren();

        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'bernd@example.org', 'tagesmail_eingeschaltet_am' => null]);
        $this->verbindung->executeStatement("UPDATE jobsuchender SET tagesmail_eingeschaltet_am = '2026-12-26 08:00:00' WHERE id = 2");

        self::assertSame(
            ['tagesmail_eingeschaltet_am' => '2026-12-26 08:00:00', 'bewertungsausfall_gemeldet_am' => null],
            $this->verbindung->fetchAssociative('SELECT tagesmail_eingeschaltet_am, bewertungsausfall_gemeldet_am FROM jobsuchender WHERE id = 2'),
        );
    }

    public function testRueckwaerts(): void
    {
        $this->migrieren();
        $migration = new Version20261225265000($this->verbindung, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            $this->verbindung->executeStatement($abfrage->getStatement());
        }

        self::assertSame(['id', 'email', 'tagesmail_eingeschaltet_am'], array_keys($this->verbindung->fetchAssociative('SELECT * FROM jobsuchender WHERE id = 1') ?: []));
    }

    private function migrieren(): void
    {
        $migration = new Version20261225265000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
