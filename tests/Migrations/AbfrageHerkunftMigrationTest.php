<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Service\Ba\BaAbfrage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261213090000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Spielt die Migration aus #182 gegen Tabellen im Zustand davor ab: Sie legt `abfrage_herkunft` an, füllt sie aus den
 * heutigen Suchprofilen und löscht einmalig die Einträge in `quellen_lauf` und `abfrage_anzeige` zu Abfragen, die aus
 * keinem Suchprofil mehr stammen (Entscheidung des PO vom 13.12.2026). Das passiert in einem eigenen Schema innerhalb
 * einer Transaktion, die am Ende zurückgerollt wird; die Test-Datenbank bleibt unberührt.
 */
final class AbfrageHerkunftMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_abfrage_herkunft');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_abfrage_herkunft');
        // Nur die Spalten, die die Migration liest oder löscht
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, wohnort_label VARCHAR(255) DEFAULT NULL, wohnort_lat DOUBLE PRECISION DEFAULT NULL, wohnort_lon DOUBLE PRECISION DEFAULT NULL, loeschung_beantragt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE suchprofil (id INT NOT NULL, aktiv BOOLEAN NOT NULL, keywords JSON NOT NULL, umkreis_km INT DEFAULT NULL, remote_modus VARCHAR(20) NOT NULL, vermittler_ausschliessen BOOLEAN NOT NULL, jobsuchender_id INT NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE anzeige (id INT NOT NULL, quelle VARCHAR(50) NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE quellen_lauf (id INT NOT NULL, quelle VARCHAR(50) NOT NULL, abfrage_schluessel TEXT DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE abfrage_anzeige (id INT NOT NULL, abfrage_schluessel TEXT NOT NULL, anzeige_id INT NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testFuelltDieHerkunftAusAllenSuchprofilenUndLoeschtSuchdatenOhneSuchprofil(): void
    {
        // Anna in Köln: ein aktives Suchprofil mit zwei Keywords (eins doppelt in anderer Schreibweise) und ein
        // inaktives „nur remote“ ohne Vermittler.
        $this->jobsuchender(1, 'Köln', 50.94, 6.96);
        $this->suchprofil(10, 1, ['PHP', 'Symfony', 'php', ' '], 30, 'egal');
        $this->suchprofil(11, 1, ['Go'], null, 'nur_remote', aktiv: false, ohneVermittler: true);
        // Bert ohne gefundenen Wohnort fragt deutschlandweit ab; Carla ist in der Löschfrist.
        $this->jobsuchender(2, 'Bonn', null, null);
        $this->suchprofil(20, 2, ['PHP'], 25, 'remote_oder_hybrid');
        $this->jobsuchender(3, 'Köln', 50.94, 6.96, inLoeschfrist: true);
        $this->suchprofil(30, 3, ['Java'], 30, 'egal');

        $php = (new BaAbfrage('PHP', 'Köln', 30, false))->schluessel();
        $symfony = (new BaAbfrage('Symfony', 'Köln', 30, false))->schluessel();
        $go = BaAbfrage::deutschlandweit('Go', true)->schluessel();
        $phpDeutschlandweit = BaAbfrage::deutschlandweit('PHP', false)->schluessel();
        $java = (new BaAbfrage('Java', 'Köln', 30, false))->schluessel();
        $frueher = (new BaAbfrage('Perl', 'Bonn', 20, false))->schluessel();

        $this->verbindung->insert('anzeige', ['id' => 1, 'quelle' => 'ba']);
        $id = 0;
        foreach ([$php, $symfony, $go, $phpDeutschlandweit, $java, $frueher] as $schluessel) {
            ++$id;
            $this->verbindung->insert('quellen_lauf', ['id' => $id, 'quelle' => 'ba', 'abfrage_schluessel' => $schluessel]);
            $this->verbindung->insert('abfrage_anzeige', ['id' => $id, 'abfrage_schluessel' => $schluessel, 'anzeige_id' => 1]);
        }
        // Ein Lauf ohne Abfrage (künftige Quellen wie Feed oder Postfach) bleibt.
        $this->verbindung->insert('quellen_lauf', ['id' => 99, 'quelle' => 'feed', 'abfrage_schluessel' => null]);

        $this->migrieren();

        self::assertSame([
            ['jobsuchender_id' => 1, 'quelle' => 'ba', 'abfrage_schluessel' => $go],
            ['jobsuchender_id' => 1, 'quelle' => 'ba', 'abfrage_schluessel' => $php],
            ['jobsuchender_id' => 1, 'quelle' => 'ba', 'abfrage_schluessel' => $symfony],
            ['jobsuchender_id' => 2, 'quelle' => 'ba', 'abfrage_schluessel' => $phpDeutschlandweit],
            ['jobsuchender_id' => 3, 'quelle' => 'ba', 'abfrage_schluessel' => $java],
        ], $this->verbindung->fetchAllAssociative('SELECT jobsuchender_id, quelle, abfrage_schluessel FROM abfrage_herkunft ORDER BY jobsuchender_id, abfrage_schluessel'));

        // Nur die frühere Abfrage verschwindet, aus beiden Tabellen.
        self::assertSame([1, 2, 3, 4, 5, 99], $this->ids('quellen_lauf'));
        self::assertSame([1, 2, 3, 4, 5], $this->ids('abfrage_anzeige'));
    }

    public function testOhneSuchprofileVerschwindenAlleSuchdatenDerBa(): void
    {
        $this->verbindung->insert('anzeige', ['id' => 1, 'quelle' => 'ba']);
        $this->verbindung->insert('quellen_lauf', ['id' => 1, 'quelle' => 'ba', 'abfrage_schluessel' => (new BaAbfrage('PHP', 'Köln', 30, false))->schluessel()]);
        $this->verbindung->insert('abfrage_anzeige', ['id' => 1, 'abfrage_schluessel' => 'php', 'anzeige_id' => 1]);

        $this->migrieren();

        self::assertSame([], $this->ids('quellen_lauf'));
        self::assertSame([], $this->ids('abfrage_anzeige'));
        self::assertSame([], $this->ids('abfrage_herkunft'));
    }

    /**
     * @return list<int>
     */
    private function ids(string $tabelle): array
    {
        return array_map(static function (mixed $id): int {
            \assert(\is_int($id));

            return $id;
        }, $this->verbindung->fetchFirstColumn(\sprintf('SELECT id FROM %s ORDER BY id', $tabelle)));
    }

    private function jobsuchender(int $id, ?string $wohnort, ?float $lat, ?float $lon, bool $inLoeschfrist = false): void
    {
        $this->verbindung->insert('jobsuchender', [
            'id' => $id,
            'wohnort_label' => $wohnort,
            'wohnort_lat' => $lat,
            'wohnort_lon' => $lon,
            'loeschung_beantragt_am' => $inLoeschfrist ? '2026-12-12 10:00:00' : null,
        ]);
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofil(int $id, int $jobsuchenderId, array $keywords, ?int $umkreisKm, string $remoteModus, bool $aktiv = true, bool $ohneVermittler = false): void
    {
        $this->verbindung->insert('suchprofil', [
            'id' => $id,
            'aktiv' => $aktiv ? 'true' : 'false',
            'keywords' => json_encode($keywords, \JSON_THROW_ON_ERROR),
            'umkreis_km' => $umkreisKm,
            'remote_modus' => $remoteModus,
            'vermittler_ausschliessen' => $ohneVermittler ? 'true' : 'false',
            'jobsuchender_id' => $jobsuchenderId,
        ]);
    }

    private function migrieren(): void
    {
        $migration = new Version20261213090000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            /** @var array<string, string|int> $parameter */
            $parameter = $abfrage->getParameters();
            $this->verbindung->executeStatement($abfrage->getStatement(), $parameter);
        }
    }
}
