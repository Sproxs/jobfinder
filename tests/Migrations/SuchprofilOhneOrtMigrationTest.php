<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261128040000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Spielt die Migration gegen eine Tabelle `suchprofil` im alten Zustand ab. Das passiert in einem eigenen
 * Schema innerhalb einer Transaktion, die am Ende zurückgerollt wird; die Test-Datenbank bleibt unberührt.
 */
final class SuchprofilOhneOrtMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_suchprofil_ohne_ort');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_suchprofil_ohne_ort');
        // Tabelle wie nach Version20261124202912 (ohne Fremdschlüssel)
        $this->verbindung->executeStatement('CREATE TABLE suchprofil (id INT NOT NULL, name VARCHAR(255) NOT NULL, aktiv BOOLEAN NOT NULL, keywords JSON NOT NULL, ausschluss_keywords JSON NOT NULL, ort_label VARCHAR(255) DEFAULT NULL, ort_lat DOUBLE PRECISION DEFAULT NULL, ort_lon DOUBLE PRECISION DEFAULT NULL, umkreis_km INT DEFAULT NULL, remote_modus VARCHAR(20) NOT NULL, mindestgehalt INT DEFAULT NULL, vermittler_ausschliessen BOOLEAN NOT NULL, ausgeschlossene_firmen JSON NOT NULL, ausgeschlossene_branchen JSON NOT NULL, geaendert_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, jobsuchender_id INT NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testEntferntDenOrtUndMachtAusVorOrtOkayEgal(): void
    {
        $this->alt(1, 'vor_ort_okay', 'Penzberg', 30);
        $this->alt(2, 'egal', 'München', 25);
        $this->alt(3, 'remote_oder_hybrid', 'Berlin', 50);
        $this->alt(4, 'nur_remote', null, null);
        $this->alt(5, 'nur_remote', 'Hamburg', 40);

        $this->migrieren();

        self::assertSame([
            ['id' => 1, 'remote_modus' => 'egal', 'umkreis_km' => 30],
            ['id' => 2, 'remote_modus' => 'egal', 'umkreis_km' => 25],
            ['id' => 3, 'remote_modus' => 'remote_oder_hybrid', 'umkreis_km' => 50],
            ['id' => 4, 'remote_modus' => 'nur_remote', 'umkreis_km' => null],
            ['id' => 5, 'remote_modus' => 'nur_remote', 'umkreis_km' => null],
        ], $this->verbindung->fetchAllAssociative('SELECT id, remote_modus, umkreis_km FROM suchprofil ORDER BY id'));

        $spalten = $this->verbindung->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'migration_suchprofil_ohne_ort' AND table_name = 'suchprofil'");
        self::assertNotContains('ort_label', $spalten);
        self::assertNotContains('ort_lat', $spalten);
        self::assertNotContains('ort_lon', $spalten);
        self::assertContains('umkreis_km', $spalten);
    }

    private function alt(int $id, string $remoteModus, ?string $ort, ?int $umkreisKm): void
    {
        $this->verbindung->insert('suchprofil', [
            'id' => $id,
            'name' => 'Profil '.$id,
            'aktiv' => 'true',
            'keywords' => '["PHP"]',
            'ausschluss_keywords' => '[]',
            'ort_label' => $ort,
            'ort_lat' => null === $ort ? null : 47.75,
            'ort_lon' => null === $ort ? null : 11.37,
            'umkreis_km' => $umkreisKm,
            'remote_modus' => $remoteModus,
            'vermittler_ausschliessen' => 'false',
            'ausgeschlossene_firmen' => '[]',
            'ausgeschlossene_branchen' => '[]',
            'geaendert_am' => '2026-11-27 10:00:00',
            'jobsuchender_id' => 1,
        ]);
    }

    private function migrieren(): void
    {
        $migration = new Version20261128040000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
