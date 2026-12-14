<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261214100000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * KI-Freigabe (#196, ADR 0008): Bestehender Verbrauch lief über den eigenen Key, eine Freigabe hängt am Jobsuchenden
 * und am Admin. Spielt die Migration in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt
 * wird.
 */
final class KiFreigabeMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_ki_freigabe');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_ki_freigabe');
        // Tabellen wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE llm_verbrauch (id INT NOT NULL, jobsuchender_id INT NOT NULL, zweck VARCHAR(20) NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'admin@example.org']);
        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'anna@example.org']);
        $this->verbindung->insert('llm_verbrauch', ['id' => 1, 'jobsuchender_id' => 2, 'zweck' => 'bewerten']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehenderVerbrauchLiefUeberDenEigenenKey(): void
    {
        $this->migrieren();

        self::assertSame(
            [['id' => 1, 'key_herkunft' => 'eigener', 'key_admin_id' => null]],
            $this->verbindung->fetchAllAssociative('SELECT id, key_herkunft, key_admin_id FROM llm_verbrauch'),
        );
        // Die Version vor #196 schreibt weiter ohne die neuen Spalten (Konzept § 4.10)
        $this->verbindung->insert('llm_verbrauch', ['id' => 2, 'jobsuchender_id' => 2, 'zweck' => 'probe']);
        self::assertSame('eigener', $this->verbindung->fetchOne('SELECT key_herkunft FROM llm_verbrauch WHERE id = 2'));
    }

    public function testDieFreigabeVerschwindetMitDemJobsuchendenUndVerliertMitDemAdminNurDenVerweis(): void
    {
        $this->migrieren();
        $this->verbindung->insert('jobsuchender', ['id' => 3, 'email' => 'bert@example.org']);
        $this->verbindung->insert('ki_freigabe', ['id' => 1, 'jobsuchender_id' => 2, 'admin_id' => 1, 'tageslimit' => 50, 'erteilt_am' => '2026-12-14 10:00:00']);
        $this->verbindung->insert('ki_freigabe', ['id' => 2, 'jobsuchender_id' => 3, 'admin_id' => 1, 'tageslimit' => 50, 'erteilt_am' => '2026-12-14 10:00:00']);
        $this->verbindung->insert('llm_verbrauch', ['id' => 2, 'jobsuchender_id' => 3, 'zweck' => 'bewerten', 'key_herkunft' => 'admin', 'key_admin_id' => 1]);

        $this->verbindung->executeStatement('DELETE FROM jobsuchender WHERE id = 2');
        $this->verbindung->executeStatement('DELETE FROM jobsuchender WHERE id = 1');

        self::assertSame(
            [['id' => 2, 'jobsuchender_id' => 3, 'admin_id' => null]],
            $this->verbindung->fetchAllAssociative('SELECT id, jobsuchender_id, admin_id FROM ki_freigabe'),
        );
        self::assertSame(
            ['key_herkunft' => 'admin', 'key_admin_id' => null],
            $this->verbindung->fetchAssociative('SELECT key_herkunft, key_admin_id FROM llm_verbrauch WHERE id = 2'),
        );
    }

    public function testJederJobsuchendeHatHoechstensEineFreigabe(): void
    {
        $this->migrieren();
        $this->verbindung->insert('ki_freigabe', ['id' => 1, 'jobsuchender_id' => 2, 'admin_id' => 1, 'tageslimit' => 50, 'erteilt_am' => '2026-12-14 10:00:00']);

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->verbindung->insert('ki_freigabe', ['id' => 2, 'jobsuchender_id' => 2, 'admin_id' => 1, 'tageslimit' => 10, 'erteilt_am' => '2026-12-14 11:00:00']);
    }

    private function migrieren(): void
    {
        $migration = new Version20261214100000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
