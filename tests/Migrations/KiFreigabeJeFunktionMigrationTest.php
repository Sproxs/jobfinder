<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261226287000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * KI-Freigabe je Funktion (#287): Bestehende Freigaben behalten Bewerten und Vorausfüllen mit ihrem Stand, die Version
 * davor schreibt weiter ohne die neuen Spalten. Spielt die Migration in einem eigenen Schema innerhalb einer
 * Transaktion ab, die am Ende zurückgerollt wird.
 */
final class KiFreigabeJeFunktionMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_ki_freigabe_funktion');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_ki_freigabe_funktion');
        // Tabelle wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE ki_freigabe (id INT NOT NULL, jobsuchender_id INT NOT NULL, tageslimit INT NOT NULL, erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, zugestimmt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, beendet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('ki_freigabe', ['id' => 1, 'jobsuchender_id' => 1, 'tageslimit' => 50, 'erteilt_am' => '2026-12-14 10:00:00', 'zugestimmt_am' => '2026-12-14 11:00:00']);
        $this->verbindung->insert('ki_freigabe', ['id' => 2, 'jobsuchender_id' => 2, 'tageslimit' => 50, 'erteilt_am' => '2026-12-15 10:00:00']);
        $this->verbindung->insert('ki_freigabe', ['id' => 3, 'jobsuchender_id' => 3, 'tageslimit' => 50, 'erteilt_am' => '2026-12-15 10:00:00', 'zugestimmt_am' => '2026-12-15 11:00:00', 'beendet_am' => '2026-12-16 10:00:00']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeFreigabenBehaltenBeideFunktionenMitIhremStand(): void
    {
        $this->migrieren();

        self::assertSame([
            ['id' => 1, 'bewerten_erteilt_am' => '2026-12-14 10:00:00', 'bewerten_zugestimmt_am' => '2026-12-14 11:00:00', 'vorausfuellen_erteilt_am' => '2026-12-14 10:00:00', 'vorausfuellen_zugestimmt_am' => '2026-12-14 11:00:00'],
            ['id' => 2, 'bewerten_erteilt_am' => '2026-12-15 10:00:00', 'bewerten_zugestimmt_am' => null, 'vorausfuellen_erteilt_am' => '2026-12-15 10:00:00', 'vorausfuellen_zugestimmt_am' => null],
            ['id' => 3, 'bewerten_erteilt_am' => null, 'bewerten_zugestimmt_am' => null, 'vorausfuellen_erteilt_am' => null, 'vorausfuellen_zugestimmt_am' => null],
        ], $this->verbindung->fetchAllAssociative('SELECT id, bewerten_erteilt_am, bewerten_zugestimmt_am, vorausfuellen_erteilt_am, vorausfuellen_zugestimmt_am FROM ki_freigabe ORDER BY id'));
    }

    public function testDieVersionDavorSchreibtWeiterOhneDieNeuenSpalten(): void
    {
        $this->migrieren();

        $this->verbindung->insert('ki_freigabe', ['id' => 4, 'jobsuchender_id' => 4, 'tageslimit' => 10, 'erteilt_am' => '2026-12-26 10:00:00']);
        $this->verbindung->executeStatement("UPDATE ki_freigabe SET zugestimmt_am = '2026-12-26 11:00:00' WHERE id = 4");

        self::assertSame(
            ['zugestimmt_am' => '2026-12-26 11:00:00', 'bewerten_erteilt_am' => null],
            $this->verbindung->fetchAssociative('SELECT zugestimmt_am, bewerten_erteilt_am FROM ki_freigabe WHERE id = 4'),
        );
    }

    private function migrieren(): void
    {
        $migration = new Version20261226287000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
