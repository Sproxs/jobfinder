<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261212090000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Bestehende Konten gelten als bestätigt (#137, ADR 0007). Spielt die Migration gegen eine Tabelle `jobsuchender`
 * im alten Zustand ab, in einem eigenen Schema innerhalb einer Transaktion, die am Ende zurückgerollt wird.
 */
final class BestehendeKontenBestaetigtMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_konten_bestaetigt');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_konten_bestaetigt');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, passwort VARCHAR(255) NOT NULL, ist_admin BOOLEAN DEFAULT false NOT NULL, registriert_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeKontenSindSeitIhrerRegistrierungBestaetigt(): void
    {
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'admin@example.org', 'passwort' => 'hash-1', 'ist_admin' => 'true', 'registriert_am' => '2026-12-08 09:15:00']);
        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'zweite@example.org', 'passwort' => 'hash-2', 'ist_admin' => 'false', 'registriert_am' => '2026-12-10 18:30:00']);

        $this->migrieren();

        self::assertSame([
            ['id' => 1, 'passwort' => 'hash-1', 'ist_admin' => true, 'bestaetigt_am' => '2026-12-08 09:15:00'],
            ['id' => 2, 'passwort' => 'hash-2', 'ist_admin' => false, 'bestaetigt_am' => '2026-12-10 18:30:00'],
        ], $this->verbindung->fetchAllAssociative('SELECT id, passwort, ist_admin, bestaetigt_am FROM jobsuchender ORDER BY id'));
    }

    /** Konten, die nach der Migration entstehen, sind ohne Klick auf den Link unbestätigt. */
    public function testNeueKontenSindUnbestaetigtUndLinksHaengenAmKonto(): void
    {
        $this->migrieren();

        $this->verbindung->insert('jobsuchender', ['id' => 3, 'email' => 'neu@example.org', 'passwort' => '', 'registriert_am' => '2026-12-12 10:00:00']);
        $this->verbindung->insert('konto_link', ['jobsuchender_id' => 3, 'zweck' => 'bestaetigen', 'token_hash' => str_repeat('a', 64), 'passwort_hash' => 'hash', 'erstellt_am' => '2026-12-12 10:00:00', 'gueltig_bis' => '2026-12-14 10:00:00']);

        self::assertNull($this->verbindung->fetchOne('SELECT bestaetigt_am FROM jobsuchender WHERE id = 3'));

        // Mit dem Konto verschwinden seine Links.
        $this->verbindung->executeStatement('DELETE FROM jobsuchender WHERE id = 3');
        self::assertSame([], $this->verbindung->fetchAllAssociative('SELECT id FROM konto_link'));
    }

    private function migrieren(): void
    {
        $migration = new Version20261212090000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
