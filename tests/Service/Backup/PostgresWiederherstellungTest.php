<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\DatenbankdumpFehlgeschlagen;
use App\Service\Backup\PostgresDatenbankdump;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Sichert und spielt die Test-Datenbank dieses Prozesses mit dem echten pg_dump, pg_restore und
 * psql zurück (#158). Braucht die Client-Programme mindestens in der Version des Servers: im
 * App-Container, im Werkzeug-Image von bin/check-cloud.sh und in der CI (PostgreSQL-Client 18).
 *
 * Jeder Test hinterlässt die Datenbank im Stand der Migrationen; was er zusätzlich anlegt, heißt
 * `probe_…` und wird in tearDown() entfernt.
 */
final class PostgresWiederherstellungTest extends KernelTestCase
{
    /** Legt die Tabelle `sessions` an (#141) und hat ein down(). */
    private const string MIGRATION_SESSIONS = 'DoctrineMigrations\Version20261211083352';

    /** Was selteneObjekteAnlegen() anlegt, wie es selteneObjekte() zählt. */
    private const array SELTENE_OBJEKTE = [
        'Collation' => 1,
        'Wörterbuch der Volltextsuche' => 1,
        'Konfiguration der Volltextsuche' => 1,
        'Operator' => 1,
    ];

    /** Was typenUndRoutinenAnlegen() anlegt, wie es typenUndRoutinen() meldet. */
    private const array TYPEN_UND_ROUTINEN = [
        'Typ probe_bereich' => true,
        'Typ probe_plz' => true,
        'Typ probe_paar' => true,
        'Routine probe_bereich' => true,
        'Routine probe_zaehler' => true,
        'Routine probe_summe' => true,
        'Routine probe_prozedur' => true,
    ];

    /** @var list<string> */
    private array $dateien = [];

    protected function tearDown(): void
    {
        foreach ($this->dateien as $datei) {
            if (is_file($datei)) {
                unlink($datei);
            }
        }

        $verbindung = $this->verbindung();
        $verbindung->executeStatement('DROP SCHEMA IF EXISTS probe_schema CASCADE');
        $verbindung->executeStatement('DROP EXTENSION IF EXISTS citext CASCADE');
        $verbindung->executeStatement('DROP VIEW IF EXISTS probe_sicht');
        $verbindung->executeStatement('DROP MATERIALIZED VIEW IF EXISTS probe_materialisiert');
        $verbindung->executeStatement('DROP TABLE IF EXISTS probe_partitioniert CASCADE');
        $verbindung->executeStatement('DROP TABLE IF EXISTS probe_neue_tabelle, probe_nach_dump, probe_gross, probe_mit_pruefung, probe_nachschlag, probe_mit_sortierung CASCADE');
        $verbindung->executeStatement('DROP SEQUENCE IF EXISTS probe_sequenz');
        $verbindung->executeStatement('DROP FUNCTION IF EXISTS probe_funktion(), probe_pruefung(integer) CASCADE');
        $verbindung->executeStatement('DROP TYPE IF EXISTS probe_status');
        $verbindung->executeStatement('DROP TABLE IF EXISTS probe_mit_bereich CASCADE');
        $verbindung->executeStatement('DROP AGGREGATE IF EXISTS probe_zaehler(*)');
        $verbindung->executeStatement('DROP AGGREGATE IF EXISTS probe_summe(integer)');
        $verbindung->executeStatement('DROP PROCEDURE IF EXISTS probe_prozedur()');
        $verbindung->executeStatement('DROP TYPE IF EXISTS probe_bereich, probe_paar, probe_huelle CASCADE');
        $verbindung->executeStatement('DROP DOMAIN IF EXISTS probe_plz CASCADE');
        $verbindung->executeStatement('DROP OPERATOR CLASS IF EXISTS probe_klasse USING btree CASCADE');
        $verbindung->executeStatement('DROP OPERATOR FAMILY IF EXISTS probe_klasse USING btree CASCADE');
        $verbindung->executeStatement('DROP OPERATOR FAMILY IF EXISTS probe_familie USING btree CASCADE');
        $verbindung->executeStatement('DROP OPERATOR IF EXISTS public.===(integer, integer) CASCADE');
        $verbindung->executeStatement('DROP TEXT SEARCH CONFIGURATION IF EXISTS probe_suche CASCADE');
        $verbindung->executeStatement('DROP TEXT SEARCH DICTIONARY IF EXISTS probe_woerterbuch CASCADE');
        $verbindung->executeStatement('DROP TEXT SEARCH PARSER IF EXISTS probe_zerleger CASCADE');
        $verbindung->executeStatement('DROP TEXT SEARCH TEMPLATE IF EXISTS probe_vorlage CASCADE');
        $verbindung->executeStatement('DROP CONVERSION IF EXISTS probe_konvertierung CASCADE');
        $verbindung->executeStatement('DROP COLLATION IF EXISTS probe_sortierung CASCADE');
        $verbindung->executeStatement('DROP PUBLICATION IF EXISTS probe_veroeffentlichung');
        $verbindung->executeStatement('SELECT lo_unlink(oid) FROM pg_largeobject_metadata');
        $verbindung->executeStatement("DELETE FROM doctrine_migration_versions WHERE version LIKE 'DoctrineMigrations\\\\Probe%'");
        $verbindung->executeStatement("DELETE FROM einstellung WHERE schluessel LIKE 'probe_%'");
        $verbindung->executeStatement('DELETE FROM sessions');

        parent::tearDown();
    }

    public function testEntferntAllesWasNichtImDumpSteht(): void
    {
        $verbindung = $this->verbindung();
        $verbindung->insert('einstellung', ['schluessel' => 'probe_wert', 'wert' => 'vorher']);
        $versionen = $this->migrationsversionen();
        $dump = $this->sichern();

        // Was eine neuere Migration anlegen könnte, samt Eintrag in doctrine_migration_versions
        $verbindung->executeStatement('CREATE TABLE probe_neue_tabelle (id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, nummer SERIAL, name TEXT NOT NULL)');
        $verbindung->executeStatement("INSERT INTO probe_neue_tabelle (name) VALUES ('neu')");
        $verbindung->executeStatement('CREATE SEQUENCE probe_sequenz');
        $verbindung->executeStatement("CREATE TYPE probe_status AS ENUM ('neu', 'alt')");
        $verbindung->executeStatement("CREATE FUNCTION probe_funktion() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
        $verbindung->executeStatement('CREATE VIEW probe_sicht AS SELECT id FROM probe_neue_tabelle');
        $verbindung->executeStatement('CREATE MATERIALIZED VIEW probe_materialisiert AS SELECT 1 AS wert');
        $verbindung->executeStatement('CREATE TABLE probe_partitioniert (id INT) PARTITION BY RANGE (id)');
        $verbindung->executeStatement('CREATE TABLE probe_partition PARTITION OF probe_partitioniert FOR VALUES FROM (1) TO (10)');
        $verbindung->executeStatement('CREATE SCHEMA probe_schema');
        $verbindung->executeStatement('CREATE TABLE probe_schema.tabelle (id INT)');
        $verbindung->executeStatement('CREATE EXTENSION citext');
        $verbindung->executeStatement("INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUES ('DoctrineMigrations\\Probe29991231000000', NOW(), 1)");
        $verbindung->update('einstellung', ['wert' => 'nachher'], ['schluessel' => 'probe_wert']);

        $this->dump()->wiederherstellen($dump);

        $verbindung = $this->verbindung();
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_neue_tabelle')"), 'Die neue Tabelle ist weg.');
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_neue_tabelle_id_seq')"), 'Ihre Sequenz ist weg.');
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_neue_tabelle_nummer_seq')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_sequenz')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_sicht')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_materialisiert')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_partitioniert')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regclass('public.probe_partition')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regtype('public.probe_status')"));
        self::assertNull($verbindung->fetchOne("SELECT to_regprocedure('public.probe_funktion()')"));
        self::assertFalse($verbindung->fetchOne("SELECT 1 FROM pg_namespace WHERE nspname = 'probe_schema'"));
        self::assertFalse($verbindung->fetchOne("SELECT 1 FROM pg_extension WHERE extname = 'citext'"));
        self::assertSame($versionen, $this->migrationsversionen(), 'doctrine_migration_versions entspricht dem Dump.');
        self::assertSame('vorher', $verbindung->fetchOne("SELECT wert FROM einstellung WHERE schluessel = 'probe_wert'"));
    }

    public function testEntferntTypenUndRoutinenDieNichtImDumpStehen(): void
    {
        $dump = $this->sichern();

        $this->typenUndRoutinenAnlegen();
        $verbindung = $this->verbindung();
        // Deklariert, aber nie definiert
        $verbindung->executeStatement('CREATE TYPE probe_huelle');
        self::assertEquals(self::TYPEN_UND_ROUTINEN + ['Typ probe_huelle' => true], array_filter($this->typenUndRoutinen()));

        $this->dump()->wiederherstellen($dump);

        self::assertSame([], array_filter($this->typenUndRoutinen()), 'Nichts davon steht im Dump, also ist alles weg.');
    }

    public function testEinDumpMitTypenUndRoutinenLaesstSichEinspielen(): void
    {
        // Die Konstruktorfunktionen eines Range-Typs lassen sich nicht einzeln entfernen, und ein
        // Aggregat ohne Argumente heißt beim Entfernen probe_zaehler(*)
        $this->typenUndRoutinenAnlegen();
        $verbindung = $this->verbindung();
        $verbindung->executeStatement('CREATE TABLE probe_mit_bereich (bereich probe_bereich, plz probe_plz, paar probe_paar)');
        $verbindung->executeStatement("INSERT INTO probe_mit_bereich VALUES (probe_bereich(1, 5), '12345', ROW(1, 2))");
        $dump = $this->sichern();

        // Zweimal: in die unveränderte und in die gerade wiederhergestellte Datenbank
        foreach (['unverändert', 'wiederhergestellt'] as $stand) {
            $this->verbindung()->executeStatement('DELETE FROM probe_mit_bereich');

            $this->dump()->wiederherstellen($dump);

            $verbindung = $this->verbindung();
            self::assertSame(self::TYPEN_UND_ROUTINEN, array_filter($this->typenUndRoutinen()), $stand);
            self::assertSame(
                [['bereich' => '[1,5)', 'plz' => '12345', 'paar' => '(1,2)']],
                $verbindung->fetchAllAssociative('SELECT bereich::text, plz::text, paar::text FROM probe_mit_bereich'),
                $stand,
            );
            self::assertEquals(1, $verbindung->fetchOne('SELECT probe_zaehler(*) FROM probe_mit_bereich'), $stand);
        }
    }

    public function testEntferntAuchSeltenereObjektartenDieNichtImDumpStehen(): void
    {
        $dump = $this->sichern();

        // Was im Schema public außer Tabellen, Sichten, Sequenzen, Funktionen und Typen liegen kann
        $verbindung = $this->verbindung();
        $this->selteneObjekteAnlegen();
        $verbindung->executeStatement('CREATE OPERATOR FAMILY probe_familie USING btree');
        $verbindung->executeStatement('CREATE OPERATOR CLASS probe_klasse FOR TYPE integer USING btree AS OPERATOR 1 <, FUNCTION 1 btint4cmp(integer, integer)');
        $verbindung->executeStatement('CREATE TEXT SEARCH PARSER probe_zerleger (START = prsd_start, GETTOKEN = prsd_nexttoken, END = prsd_end, LEXTYPES = prsd_lextype)');
        $verbindung->executeStatement('CREATE TEXT SEARCH TEMPLATE probe_vorlage (LEXIZE = dsimple_lexize)');
        $verbindung->executeStatement("CREATE CONVERSION probe_konvertierung FOR 'LATIN1' TO 'UTF8' FROM iso8859_1_to_utf8");
        self::assertSame(self::SELTENE_OBJEKTE + [
            'Operatorfamilie' => 2, // probe_familie und die Familie, die mit probe_klasse entsteht
            'Operatorklasse' => 1,
            'Zerleger der Volltextsuche' => 1,
            'Vorlage der Volltextsuche' => 1,
            'Konvertierung' => 1,
        ], array_filter($this->selteneObjekte()));

        $this->dump()->wiederherstellen($dump);

        self::assertSame([], array_filter($this->selteneObjekte()), 'Nichts davon steht im Dump, also ist alles weg.');
    }

    public function testEinDumpMitSeltenerenObjektartenLaesstSichEinspielen(): void
    {
        // Der Dump enthält auch Objekte, die in keinem Schema liegen und die das Entfernen deshalb
        // stehen lässt: ein Large Object und eine Publikation. pg_restore ersetzt sie selbst.
        $verbindung = $this->verbindung();
        $this->selteneObjekteAnlegen();
        $verbindung->executeStatement('CREATE TABLE probe_mit_sortierung (name TEXT COLLATE probe_sortierung)');
        $verbindung->executeStatement("INSERT INTO probe_mit_sortierung VALUES ('vorher')");
        $verbindung->executeStatement('CREATE PUBLICATION probe_veroeffentlichung');
        $largeObject = $verbindung->fetchOne("SELECT lo_from_bytea(0, 'vorher'::bytea)");
        $dump = $this->sichern();

        // Zweimal: in die unveränderte und in die gerade wiederhergestellte Datenbank
        foreach (['unverändert', 'wiederhergestellt'] as $stand) {
            $this->verbindung()->executeStatement("UPDATE probe_mit_sortierung SET name = 'nachher'");

            $this->dump()->wiederherstellen($dump);

            $verbindung = $this->verbindung();
            self::assertSame(self::SELTENE_OBJEKTE, array_filter($this->selteneObjekte()), $stand);
            self::assertSame(['vorher'], $verbindung->fetchFirstColumn('SELECT name FROM probe_mit_sortierung'), $stand);
            self::assertSame(1, $verbindung->fetchOne("SELECT count(*) FROM pg_publication WHERE pubname = 'probe_veroeffentlichung'"), $stand);
            self::assertSame('vorher', $verbindung->fetchOne("SELECT convert_from(lo_get(?), 'UTF8')", [$largeObject]), $stand);
            self::assertSame(1, $verbindung->fetchOne('SELECT count(*) FROM pg_largeobject_metadata'), $stand);
        }
    }

    public function testNachEinemAelterenDumpLaufenDieMigrationenWiederDurch(): void
    {
        try {
            // Stand vor der Migration, die `sessions` anlegt
            $this->konsole(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION_SESSIONS], '--down' => true]);
            $aelter = $this->sichern();
            $this->konsole(['command' => 'doctrine:migrations:migrate']);
            self::assertNotNull($this->verbindung()->fetchOne("SELECT to_regclass('public.sessions')"));

            $this->dump()->wiederherstellen($aelter);

            self::assertNull($this->verbindung()->fetchOne("SELECT to_regclass('public.sessions')"), 'Die Tabelle aus der neueren Migration ist weg.');
            self::assertNotContains(self::MIGRATION_SESSIONS, $this->migrationsversionen());

            $this->konsole(['command' => 'doctrine:migrations:migrate']);
            self::assertContains(self::MIGRATION_SESSIONS, $this->migrationsversionen());
            // Exit-Code 0 nur, wenn Mapping und Datenbank „in sync“ sind (konsole() prüft ihn). Auf
            // die Ausgabe ist kein Verlass: phpunit.dist.xml setzt SHELL_VERBOSITY=-1.
            $this->konsole(['command' => 'doctrine:schema:validate']);
        } finally {
            $this->konsole(['command' => 'doctrine:migrations:migrate', '--allow-no-migration' => true]);
        }
    }

    public function testEineBeschaedigteDateiAendertNichts(): void
    {
        // Genug Daten, dass die abgeschnittene Datei mitten in den Daten endet: pg_restore liefert
        // psql dann schon einen Teil des Dumps, bevor es abbricht.
        $this->verbindung()->executeStatement('CREATE TABLE probe_gross AS SELECT g AS nummer, md5(g::text) AS text FROM generate_series(1, 20000) g');
        $dump = $this->sichern();
        $verbindung = $this->verbindung();
        $verbindung->executeStatement('CREATE TABLE probe_nach_dump (name TEXT)');
        $verbindung->executeStatement("INSERT INTO probe_nach_dump VALUES ('bleibt')");
        $verbindung->insert('einstellung', ['schluessel' => 'probe_wert', 'wert' => 'nach dem Dump']);

        $inhalt = (string) file_get_contents($dump);
        $abgeschnitten = $this->datei();
        file_put_contents($abgeschnitten, substr($inhalt, 0, intdiv(\strlen($inhalt), 2)));
        $kaputt = $this->datei();
        file_put_contents($kaputt, 'kein Dump');

        foreach ([$abgeschnitten, $kaputt] as $datei) {
            try {
                $this->dump()->wiederherstellen($datei);
                self::fail('Wiederherstellen aus einer beschädigten Datei muss scheitern.');
            } catch (DatenbankdumpFehlgeschlagen $e) {
                self::assertStringContainsString('pg_restore', $e->getMessage());
            }

            $this->assertUnveraendertNachDemDump();
            self::assertEquals(20000, $this->verbindung()->fetchOne('SELECT count(*) FROM probe_gross'));
        }
    }

    public function testScheitertDasEinspielenBleibtDieDatenbankUnveraendert(): void
    {
        // Eine Prüfung, die beim Einspielen der Daten scheitert: pg_restore setzt einen leeren
        // search_path, die Funktion findet ihre Tabelle dann nicht. Bis dahin hat die
        // Wiederherstellung schon alles entfernt und die ersten Tabellen angelegt.
        $verbindung = $this->verbindung();
        $verbindung->executeStatement('CREATE TABLE probe_nachschlag (wert INT)');
        $verbindung->executeStatement("CREATE FUNCTION probe_pruefung(integer) RETURNS boolean LANGUAGE sql AS 'SELECT count(*) >= 0 FROM probe_nachschlag'");
        $verbindung->executeStatement('CREATE TABLE probe_mit_pruefung (wert INT CHECK (probe_pruefung(wert)), name TEXT)');
        $verbindung->executeStatement("INSERT INTO probe_mit_pruefung VALUES (1, 'probe-inhalt-einer-zeile')");
        $dump = $this->sichern();
        $verbindung->executeStatement('CREATE TABLE probe_nach_dump (name TEXT)');
        $verbindung->executeStatement("INSERT INTO probe_nach_dump VALUES ('bleibt')");
        $verbindung->insert('einstellung', ['schluessel' => 'probe_wert', 'wert' => 'nach dem Dump']);

        try {
            $this->dump()->wiederherstellen($dump);
            self::fail('Das Einspielen muss an der Prüfung scheitern.');
        } catch (DatenbankdumpFehlgeschlagen $e) {
            self::assertStringContainsString('probe_nachschlag', $e->getMessage());
            // Nur die Fehlerzeile: keine Zeile aus den Daten des Dumps, kein SQL, kein Kontext
            self::assertStringNotContainsString('probe-inhalt-einer-zeile', $e->getMessage());
            self::assertStringNotContainsString('SELECT', $e->getMessage());
            self::assertStringNotContainsString('COPY', $e->getMessage());
            self::assertSame(1, substr_count($e->getMessage(), "\n") + 1, $e->getMessage());
        }

        $this->assertUnveraendertNachDemDump();
        self::assertEquals(1, $this->verbindung()->fetchOne('SELECT count(*) FROM probe_mit_pruefung'));
    }

    public function testSessionsSindNachDemWiederherstellenLeer(): void
    {
        // Session-IDs sind gültige Anmeldungen (#141): Der Dump hat die Tabelle, aber nicht ihre Daten
        $this->verbindung()->executeStatement("INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES ('probe', decode('78', 'hex'), 2147483647, 0)");
        $dump = $this->sichern();

        $this->dump()->wiederherstellen($dump);

        self::assertNotNull($this->verbindung()->fetchOne("SELECT to_regclass('public.sessions')"), 'Die Tabelle sessions steht im Dump.');
        self::assertEquals(0, $this->verbindung()->fetchOne('SELECT count(*) FROM sessions'));
    }

    private function assertUnveraendertNachDemDump(): void
    {
        $verbindung = $this->verbindung();
        self::assertSame(['bleibt'], $verbindung->fetchFirstColumn('SELECT name FROM probe_nach_dump'), 'Die Tabelle, die nicht im Dump steht, ist noch da.');
        self::assertSame('nach dem Dump', $verbindung->fetchOne("SELECT wert FROM einstellung WHERE schluessel = 'probe_wert'"));
    }

    /**
     * Typen außer Enum sowie Aggregate und eine Prozedur; die Aggregate mit eingebauten
     * Funktionen, damit sie nicht schon mit einer eigenen verschwinden.
     */
    private function typenUndRoutinenAnlegen(): void
    {
        $verbindung = $this->verbindung();
        $verbindung->executeStatement('CREATE TYPE probe_bereich AS RANGE (subtype = integer)');
        $verbindung->executeStatement("CREATE DOMAIN probe_plz AS text CHECK (VALUE ~ '^[0-9]{5}$')");
        $verbindung->executeStatement('CREATE TYPE probe_paar AS (links integer, rechts integer)');
        $verbindung->executeStatement("CREATE AGGREGATE probe_zaehler(*) (SFUNC = pg_catalog.int8inc, STYPE = bigint, INITCOND = '0')");
        $verbindung->executeStatement('CREATE AGGREGATE probe_summe(integer) (SFUNC = pg_catalog.int4pl, STYPE = integer)');
        $verbindung->executeStatement("CREATE PROCEDURE probe_prozedur() LANGUAGE sql AS 'SELECT 1'");
    }

    /**
     * Welche Typen und Routinen der Tests es im Schema public gibt.
     *
     * @return array<string, bool>
     */
    private function typenUndRoutinen(): array
    {
        $verbindung = $this->verbindung();
        $vorhanden = [];
        foreach (['probe_bereich', 'probe_plz', 'probe_paar', 'probe_huelle'] as $typ) {
            $vorhanden['Typ '.$typ] = false !== $verbindung->fetchOne("SELECT 1 FROM pg_catalog.pg_type WHERE typnamespace = 'public'::regnamespace AND typname = ?", [$typ]);
        }
        // Darunter die beiden Konstruktorfunktionen des Range-Typs
        foreach (['probe_bereich', 'probe_zaehler', 'probe_summe', 'probe_prozedur'] as $routine) {
            $vorhanden['Routine '.$routine] = false !== $verbindung->fetchOne("SELECT 1 FROM pg_catalog.pg_proc WHERE pronamespace = 'public'::regnamespace AND proname = ?", [$routine]);
        }

        return $vorhanden;
    }

    /**
     * Objekte, die ohne Superuser entstehen und sich als Teil eines Dumps wieder einspielen lassen.
     */
    private function selteneObjekteAnlegen(): void
    {
        $verbindung = $this->verbindung();
        $verbindung->executeStatement('CREATE COLLATION probe_sortierung FROM "C"');
        $verbindung->executeStatement('CREATE TEXT SEARCH DICTIONARY probe_woerterbuch (TEMPLATE = simple)');
        $verbindung->executeStatement('CREATE TEXT SEARCH CONFIGURATION probe_suche (COPY = simple)');
        // Mit einer eingebauten Funktion, damit der Operator nicht schon mit einer eigenen verschwindet
        $verbindung->executeStatement('CREATE OPERATOR public.=== (LEFTARG = integer, RIGHTARG = integer, FUNCTION = pg_catalog.int4eq)');
    }

    /**
     * Anzahl der eigenen Objekte im Schema public je Art, außer Tabellen, Sichten, Sequenzen,
     * Funktionen und Typen.
     *
     * @return array<string, int>
     */
    private function selteneObjekte(): array
    {
        $anzahl = [];
        foreach ([
            'Collation' => ['pg_collation', 'collnamespace'],
            'Wörterbuch der Volltextsuche' => ['pg_ts_dict', 'dictnamespace'],
            'Konfiguration der Volltextsuche' => ['pg_ts_config', 'cfgnamespace'],
            'Operator' => ['pg_operator', 'oprnamespace'],
            'Operatorfamilie' => ['pg_opfamily', 'opfnamespace'],
            'Operatorklasse' => ['pg_opclass', 'opcnamespace'],
            'Zerleger der Volltextsuche' => ['pg_ts_parser', 'prsnamespace'],
            'Vorlage der Volltextsuche' => ['pg_ts_template', 'tmplnamespace'],
            'Konvertierung' => ['pg_conversion', 'connamespace'],
        ] as $art => [$katalog, $spalte]) {
            $wert = $this->verbindung()->fetchOne(\sprintf("SELECT count(*) FROM pg_catalog.%s WHERE %s = 'public'::regnamespace", $katalog, $spalte));
            self::assertIsInt($wert);
            $anzahl[$art] = $wert;
        }

        return $anzahl;
    }

    /**
     * @return list<string>
     */
    private function migrationsversionen(): array
    {
        $versionen = [];
        foreach ($this->verbindung()->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') as $version) {
            self::assertIsString($version);
            $versionen[] = $version;
        }

        return $versionen;
    }

    private function sichern(): string
    {
        $datei = $this->datei();
        $this->dump()->sichern($datei);

        return $datei;
    }

    private function datei(): string
    {
        $datei = tempnam(sys_get_temp_dir(), 'probe-dump-');
        self::assertIsString($datei);
        $this->dateien[] = $datei;

        return $datei;
    }

    private function dump(): PostgresDatenbankdump
    {
        return new PostgresDatenbankdump($this->verbindung());
    }

    private function verbindung(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * Führt einen Befehl in einem frisch gestarteten Kernel aus, damit nichts aus dem Stand vor
     * der Wiederherstellung zwischengespeichert ist.
     *
     * @param array<string, mixed> $parameter
     */
    private function konsole(array $parameter): string
    {
        self::ensureKernelShutdown();
        $anwendung = new Application(self::bootKernel());
        $anwendung->setAutoExit(false);

        $eingabe = new ArrayInput($parameter);
        $eingabe->setInteractive(false);
        $ausgabe = new BufferedOutput();
        $code = $anwendung->run($eingabe, $ausgabe);
        $text = $ausgabe->fetch();

        self::assertSame(0, $code, $text);

        return $text;
    }
}
