<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261214300000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Zulassung neuer Konten (#198): Bestehende bestätigte Konten und jeder Admin gelten als zugelassen, unbestätigte
 * nicht. Spielt die Migration in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt wird.
 */
final class ZulassungMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_zulassung');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_zulassung');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, ist_admin BOOLEAN DEFAULT false NOT NULL, registriert_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, bestaetigt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'admin@example.org', 'ist_admin' => 'true', 'registriert_am' => '2026-12-01 09:00:00', 'bestaetigt_am' => '2026-12-01 09:00:00']);
        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'anna@example.org', 'ist_admin' => 'false', 'registriert_am' => '2026-12-13 10:00:00', 'bestaetigt_am' => '2026-12-13 11:00:00']);
        $this->verbindung->insert('jobsuchender', ['id' => 3, 'email' => 'bert@example.org', 'ist_admin' => 'false', 'registriert_am' => '2026-12-14 08:00:00', 'bestaetigt_am' => null]);
        // Ein Admin, der (von Hand in der Datenbank) nie bestätigt wurde, gilt trotzdem als zugelassen.
        $this->verbindung->insert('jobsuchender', ['id' => 4, 'email' => 'carl@example.org', 'ist_admin' => 'true', 'registriert_am' => '2026-12-02 08:00:00', 'bestaetigt_am' => null]);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestaetigteKontenUndAdminsSindZugelassenUnbestaetigteNicht(): void
    {
        $this->migrieren();

        self::assertSame(
            [
                ['id' => 1, 'zugelassen_am' => '2026-12-01 09:00:00', 'zulassung_erinnert_am' => null],
                ['id' => 2, 'zugelassen_am' => '2026-12-13 11:00:00', 'zulassung_erinnert_am' => null],
                ['id' => 3, 'zugelassen_am' => null, 'zulassung_erinnert_am' => null],
                ['id' => 4, 'zugelassen_am' => '2026-12-02 08:00:00', 'zulassung_erinnert_am' => null],
            ],
            $this->verbindung->fetchAllAssociative('SELECT id, zugelassen_am, zulassung_erinnert_am FROM jobsuchender ORDER BY id'),
        );
    }

    public function testDieVersionVorDerZulassungSchreibtWeiterOhneDieNeuenSpalten(): void
    {
        $this->migrieren();

        $this->verbindung->insert('jobsuchender', ['id' => 5, 'email' => 'dora@example.org', 'registriert_am' => '2026-12-14 12:00:00']);

        self::assertNull($this->verbindung->fetchOne('SELECT zugelassen_am FROM jobsuchender WHERE id = 5'));
    }

    private function migrieren(): void
    {
        $migration = new Version20261214300000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
