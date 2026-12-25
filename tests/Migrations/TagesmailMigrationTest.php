<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261225100000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Spalten der Tagesmail (#260): Bestehende Konten haben danach die Tagesmail aus, bestehende Treffer gelten als nicht
 * geprüft; die Version vor #260 schreibt und liest weiter ohne die neuen Spalten (Konzept § 4.10). Spielt die
 * Migration in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt wird.
 */
final class TagesmailMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_tagesmail');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_tagesmail');
        // Tabellen wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, registriert_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE sichtung (id INT NOT NULL, jobsuchender_id INT NOT NULL, ist_treffer BOOLEAN NOT NULL, treffer_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'anna@example.org', 'registriert_am' => '2026-12-01 09:00:00']);
        $this->verbindung->insert('sichtung', ['id' => 1, 'jobsuchender_id' => 1, 'ist_treffer' => 'true', 'treffer_seit' => '2026-12-20 10:00:00']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeKontenHabenDieTagesmailAusUndTrefferSindNichtGeprueft(): void
    {
        $this->migrieren();

        self::assertSame(
            [['tagesmail_eingeschaltet_am' => null, 'tagesmail_eingeplant_am' => null, 'tagesmail_zuletzt_geprueft_am' => null, 'letzte_tagesmail_am' => null]],
            $this->verbindung->fetchAllAssociative('SELECT tagesmail_eingeschaltet_am, tagesmail_eingeplant_am, tagesmail_zuletzt_geprueft_am, letzte_tagesmail_am FROM jobsuchender'),
        );
        self::assertNull($this->verbindung->fetchOne('SELECT tagesmail_geprueft_am FROM sichtung WHERE id = 1'));
    }

    public function testDieVersionVorDerTagesmailSchreibtUndAendertWeiterOhneDieNeuenSpalten(): void
    {
        $this->migrieren();

        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'bernd@example.org', 'registriert_am' => '2026-12-25 12:00:00']);
        $this->verbindung->insert('sichtung', ['id' => 2, 'jobsuchender_id' => 2, 'ist_treffer' => 'true', 'treffer_seit' => '2026-12-25 12:00:00']);
        $this->verbindung->executeStatement('UPDATE sichtung SET ist_treffer = false, treffer_seit = NULL WHERE id = 1');

        self::assertNull($this->verbindung->fetchOne('SELECT tagesmail_eingeschaltet_am FROM jobsuchender WHERE id = 2'));
        self::assertNull($this->verbindung->fetchOne('SELECT tagesmail_geprueft_am FROM sichtung WHERE id = 2'));
    }

    public function testRueckwaerts(): void
    {
        $this->migrieren();
        $migration = new Version20261225100000($this->verbindung, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            $this->verbindung->executeStatement($abfrage->getStatement());
        }

        self::assertSame(['id', 'email', 'registriert_am'], array_keys($this->verbindung->fetchAssociative('SELECT * FROM jobsuchender WHERE id = 1') ?: []));
    }

    private function migrieren(): void
    {
        $migration = new Version20261225100000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
