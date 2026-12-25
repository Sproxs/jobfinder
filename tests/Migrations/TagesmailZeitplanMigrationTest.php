<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261225200000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Stunde, Wochentage und Mindest-Score der Tagesmail (#261): Bestehende Konten behalten 7 Uhr, alle Tage und 70, auch
 * die mit eingeschalteter Tagesmail; die Version vor #261 legt weiter Konten an, ohne die neuen Spalten zu kennen
 * (Konzept § 4.10). Spielt die Migration in einem eigenen Schema innerhalb einer Transaktion ab, die am Ende
 * zurückgerollt wird.
 */
final class TagesmailZeitplanMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_tagesmail_zeitplan');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_tagesmail_zeitplan');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, email VARCHAR(180) NOT NULL, tagesmail_eingeschaltet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('jobsuchender', ['id' => 1, 'email' => 'anna@example.org', 'tagesmail_eingeschaltet_am' => '2026-12-25 10:00:00']);
        $this->verbindung->insert('jobsuchender', ['id' => 2, 'email' => 'bernd@example.org']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeKontenBehaltenSiebenUhrAlleTageUndSiebzig(): void
    {
        $this->migrieren();

        self::assertSame(
            [
                ['id' => 1, 'tagesmail_stunde' => 7, 'tagesmail_wochentage' => 127, 'tagesmail_mindest_score' => 70, 'tagesmail_hinweis_ausgeblendet_am' => null, 'tagesmail_eingeschaltet_am' => '2026-12-25 10:00:00'],
                ['id' => 2, 'tagesmail_stunde' => 7, 'tagesmail_wochentage' => 127, 'tagesmail_mindest_score' => 70, 'tagesmail_hinweis_ausgeblendet_am' => null, 'tagesmail_eingeschaltet_am' => null],
            ],
            $this->verbindung->fetchAllAssociative('SELECT id, tagesmail_stunde, tagesmail_wochentage, tagesmail_mindest_score, tagesmail_hinweis_ausgeblendet_am, tagesmail_eingeschaltet_am FROM jobsuchender ORDER BY id'),
        );
    }

    public function testDieVersionVorDemTicketLegtWeiterKontenAnUndAendertSie(): void
    {
        $this->migrieren();

        $this->verbindung->insert('jobsuchender', ['id' => 3, 'email' => 'carla@example.org', 'tagesmail_eingeschaltet_am' => null]);
        $this->verbindung->executeStatement("UPDATE jobsuchender SET tagesmail_eingeschaltet_am = '2026-12-26 08:00:00' WHERE id = 3");

        self::assertSame(
            ['tagesmail_stunde' => 7, 'tagesmail_wochentage' => 127, 'tagesmail_mindest_score' => 70],
            $this->verbindung->fetchAssociative('SELECT tagesmail_stunde, tagesmail_wochentage, tagesmail_mindest_score FROM jobsuchender WHERE id = 3'),
        );
    }

    public function testRueckwaerts(): void
    {
        $this->migrieren();
        $migration = new Version20261225200000($this->verbindung, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            $this->verbindung->executeStatement($abfrage->getStatement());
        }

        self::assertSame(['id', 'email', 'tagesmail_eingeschaltet_am'], array_keys($this->verbindung->fetchAssociative('SELECT * FROM jobsuchender WHERE id = 1') ?: []));
    }

    private function migrieren(): void
    {
        $migration = new Version20261225200000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
