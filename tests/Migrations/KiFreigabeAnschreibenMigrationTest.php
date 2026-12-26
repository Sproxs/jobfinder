<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261226288000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Anschreiben über die KI-Freigabe (#288): Bestehende Freigaben bekommen Anschreiben nicht dazu, offene Anfragen gelten
 * nicht für Anschreiben, und die Version davor schreibt weiter ohne die neuen Spalten. Spielt die Migration in einem
 * eigenen Schema innerhalb einer Transaktion ab, die am Ende zurückgerollt wird.
 */
final class KiFreigabeAnschreibenMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_ki_freigabe_anschreiben');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_ki_freigabe_anschreiben');
        // Tabellen wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE ki_freigabe (id INT NOT NULL, jobsuchender_id INT NOT NULL, tageslimit INT NOT NULL, erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, bewerten_erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, beendet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE ki_freigabe_anfrage (id INT NOT NULL, jobsuchender_id INT NOT NULL, angefragt_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, abgelehnt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->insert('ki_freigabe', ['id' => 1, 'jobsuchender_id' => 1, 'tageslimit' => 50, 'erteilt_am' => '2026-12-14 10:00:00', 'bewerten_erteilt_am' => '2026-12-14 10:00:00']);
        $this->verbindung->insert('ki_freigabe_anfrage', ['id' => 1, 'jobsuchender_id' => 2, 'angefragt_am' => '2026-12-20 10:00:00']);
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeFreigabenUndAnfragenBekommenAnschreibenNichtDazu(): void
    {
        $this->migrieren();

        self::assertSame(
            ['anschreiben_erteilt_am' => null, 'anschreiben_zugestimmt_am' => null, 'tageslimit_anschreiben' => 5, 'tageslimit_anschreiben_jobsuchender' => null],
            $this->verbindung->fetchAssociative('SELECT anschreiben_erteilt_am, anschreiben_zugestimmt_am, tageslimit_anschreiben, tageslimit_anschreiben_jobsuchender FROM ki_freigabe WHERE id = 1'),
        );
        self::assertFalse((bool) $this->verbindung->fetchOne('SELECT anschreiben_im_hinweis FROM ki_freigabe_anfrage WHERE id = 1'), 'ihr Hinweis nannte Anschreiben nicht');
    }

    public function testDieVersionDavorSchreibtWeiterOhneDieNeuenSpalten(): void
    {
        $this->migrieren();

        $this->verbindung->insert('ki_freigabe', ['id' => 2, 'jobsuchender_id' => 3, 'tageslimit' => 10, 'erteilt_am' => '2026-12-26 10:00:00', 'bewerten_erteilt_am' => '2026-12-26 10:00:00']);
        $this->verbindung->insert('ki_freigabe_anfrage', ['id' => 2, 'jobsuchender_id' => 4, 'angefragt_am' => '2026-12-26 10:00:00']);

        self::assertSame(5, $this->verbindung->fetchOne('SELECT tageslimit_anschreiben FROM ki_freigabe WHERE id = 2'));
        self::assertFalse((bool) $this->verbindung->fetchOne('SELECT anschreiben_im_hinweis FROM ki_freigabe_anfrage WHERE id = 2'));
    }

    private function migrieren(): void
    {
        $migration = new Version20261226288000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
