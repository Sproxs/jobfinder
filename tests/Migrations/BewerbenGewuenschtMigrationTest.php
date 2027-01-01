<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270101344000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * „Merken“ und „Bewerben“ getrennt (#344, Regel 10, E11): Die Migration setzt den Wunsch bei Treffern auf „Interessant“,
 * die schon eine noch nicht verschickte automatische Bewerbung haben; alle übrigen bleiben ohne. Spielt die Migration
 * gegen `sichtung` und `automatische_bewerbung` im Zustand davor ab, in einem eigenen Schema innerhalb einer
 * Transaktion, die am Ende zurückgerollt wird.
 */
final class BewerbenGewuenschtMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_bewerben_gewuenscht');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_bewerben_gewuenscht');
        // Tabellen wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE sichtung (id INT NOT NULL, bewerbungsstand VARCHAR(20) DEFAULT NULL, stand_geaendert_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE automatische_bewerbung (id INT NOT NULL, sichtung_id INT NOT NULL, zustand VARCHAR(20) NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testWunschNurBeiInteressantMitOffenerBewerbung(): void
    {
        // Interessant mit noch nicht verschickter Bewerbung, in jedem Zustand vor dem echten Versand
        $offen = ['wird_vorbereitet', 'bereit', 'wartet', 'gescheitert', 'wird_verschickt', 'probelauf'];
        foreach ($offen as $i => $zustand) {
            $this->treffer(1 + $i, 'interessant', '2026-12-30 10:0'.$i.':00', $zustand);
        }
        // Interessant, Bewerbung schon echt verschickt (der Treffer stünde sonst auf „Beworben“; trotzdem kein Wunsch)
        $this->treffer(20, 'interessant', '2026-12-30 11:00:00', 'verschickt');
        // Interessant ohne Bewerbung: gilt ab jetzt als „Gemerkt“, die Automatik nimmt ihn nur ab der Schwelle
        $this->treffer(21, 'interessant', '2026-12-30 12:00:00', null);
        // Neu mit offener Bewerbung (von der Automatik ab der Schwelle): kein Wunsch
        $this->treffer(22, 'neu', '2026-12-30 13:00:00', 'bereit');
        // Verworfen mit offener Bewerbung: kein Wunsch
        $this->treffer(23, 'verworfen', '2026-12-30 14:00:00', 'wartet');
        // Interessant ohne Zeitpunkt des Standwechsels (Altbestand): Zeitpunkt der Migration
        $this->treffer(24, 'interessant', null, 'bereit');

        $this->migrieren();

        $wunsch = $this->verbindung->fetchAllKeyValue('SELECT id, bewerben_gewuenscht_am FROM sichtung ORDER BY id');
        foreach ($offen as $i => $zustand) {
            self::assertSame('2026-12-30 10:0'.$i.':00', $wunsch[1 + $i], 'Zustand '.$zustand.': Wunsch mit dem Zeitpunkt des Wechsels auf „Interessant“');
        }
        self::assertNull($wunsch[20]);
        self::assertNull($wunsch[21]);
        self::assertNull($wunsch[22]);
        self::assertNull($wunsch[23]);
        self::assertNotNull($wunsch[24]);
        self::assertEquals(
            ['gestoppt' => 0, 'bestaetigt' => 0],
            $this->verbindung->fetchAssociative('SELECT COUNT(bewerbung_gestoppt_am) AS gestoppt, COUNT(firma_bestaetigt_am) AS bestaetigt FROM sichtung'),
            'Stopp und Bestätigung bleiben überall leer',
        );
        self::assertSame(
            ['interessant', 'neu'],
            $this->verbindung->fetchFirstColumn('SELECT DISTINCT bewerbungsstand FROM sichtung WHERE id IN (21, 22) ORDER BY bewerbungsstand'),
            'der gespeicherte Stand bleibt',
        );
    }

    private function treffer(int $id, string $stand, ?string $standGeaendertAm, ?string $zustand): void
    {
        $this->verbindung->insert('sichtung', ['id' => $id, 'bewerbungsstand' => $stand, 'stand_geaendert_am' => $standGeaendertAm]);
        if (null !== $zustand) {
            $this->verbindung->insert('automatische_bewerbung', ['id' => $id, 'sichtung_id' => $id, 'zustand' => $zustand]);
        }
    }

    private function migrieren(): void
    {
        $migration = new Version20270101344000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}
