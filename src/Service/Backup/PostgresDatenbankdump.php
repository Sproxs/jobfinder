<?php

declare(strict_types=1);

namespace App\Service\Backup;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Sichert mit `pg_dump` im komprimierten Custom-Format und spielt mit `pg_restore` und `psql` zurück.
 * Die Zugangsdaten kommen aus der Doctrine-Verbindung (DATABASE_URL) und gehen als
 * Umgebungsvariablen an die Programme, damit das Passwort nicht in der Prozessliste steht.
 *
 * Braucht pg_dump/pg_restore/psql mindestens in der Version des Servers (im Image: PostgreSQL 18).
 */
final readonly class PostgresDatenbankdump implements Datenbankdump
{
    public const int TIMEOUT_SEKUNDEN = 3600;

    /**
     * Entfernt Erweiterungen (außer plpgsql), eigene Schemas und im Schema `public` Tabellen,
     * Sichten, Sequenzen, Funktionen, Prozeduren, Aggregate, Typen (Enum, Domain, Range,
     * Composite, Shell-Typ), Collations, Konvertierungen, Operatoren samt Klassen und Familien
     * sowie die Objekte der Volltextsuche. Das Schema `public` selbst bleibt mit Besitzer und
     * Rechten stehen. Alle Befehle werden erst gesammelt und dann ausgeführt; IF EXISTS, weil
     * CASCADE manches schon mitnimmt.
     *
     * Ein eigener Basistyp (`CREATE TYPE … (INPUT = …)`, nur als Superuser mit C-Funktionen)
     * verschwindet nur mit seinen Funktionen im Schema `public`; geprüft ist das nicht.
     *
     * Nicht entfernt wird, was in keinem Schema liegt: Event-Trigger, Publikationen,
     * Subskriptionen, Foreign-Data-Wrapper und ihre Server, Sprachen, Casts, Transformationen,
     * Zugriffsmethoden und Large Objects, soweit sie nicht an einer Erweiterung oder einem
     * entfernten Objekt hängen. Sie gehören nicht unbedingt dem Jobfinder. Stehen sie im Dump,
     * ersetzt sie `pg_restore --clean --if-exists` ({@see self::wiederherstellen()}).
     */
    public const string ALLES_ENTFERNEN = <<<'SQL'
        DO $entfernen$
        DECLARE
            befehle text[];
            befehl text;
        BEGIN
            WITH erweiterungsobjekt AS (
                SELECT classid, objid FROM pg_catalog.pg_depend WHERE deptype = 'e'
            )
            SELECT coalesce(array_agg(b.befehl ORDER BY b.schritt), '{}') INTO befehle FROM (
                SELECT 1 AS schritt, format('DROP EXTENSION IF EXISTS %I CASCADE', x.extname) AS befehl
                FROM pg_catalog.pg_extension x
                WHERE x.extname <> 'plpgsql'
                UNION ALL
                SELECT 2, format('DROP SCHEMA IF EXISTS %I CASCADE', n.nspname)
                FROM pg_catalog.pg_namespace n
                WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname NOT IN ('public', 'information_schema')
                  AND NOT EXISTS (SELECT 1 FROM erweiterungsobjekt e WHERE e.classid = 'pg_catalog.pg_namespace'::regclass AND e.objid = n.oid)
                UNION ALL
                SELECT 3, format('DROP %s IF EXISTS public.%I CASCADE', CASE c.relkind
                    WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'f' THEN 'FOREIGN TABLE'
                    ELSE 'TABLE' END, c.relname)
                FROM pg_catalog.pg_class c
                WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
                  AND NOT EXISTS (SELECT 1 FROM erweiterungsobjekt e WHERE e.classid = 'pg_catalog.pg_class'::regclass AND e.objid = c.oid)
                UNION ALL
                -- Erst nach den Tabellen: Die Sequenz einer Identity-Spalte lässt sich nur mit ihr entfernen
                SELECT 4, format('DROP SEQUENCE IF EXISTS public.%I CASCADE', c.relname)
                FROM pg_catalog.pg_class c
                WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'S'
                  AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.classid = 'pg_catalog.pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('e', 'i'))
                UNION ALL
                -- Ohne Funktionen, die intern an einem Typ hängen (Konstruktoren eines Range-Typs): Sie
                -- lassen sich nur mit dem Typ entfernen (Schritt 6). Ein Aggregat ohne Argumente heißt (*).
                SELECT 5, format('DROP %s IF EXISTS public.%I(%s) CASCADE', CASE p.prokind
                    WHEN 'a' THEN 'AGGREGATE' WHEN 'p' THEN 'PROCEDURE' ELSE 'FUNCTION' END,
                    p.proname, CASE WHEN p.prokind = 'a' AND pg_catalog.pg_get_function_identity_arguments(p.oid) = ''
                        THEN '*' ELSE pg_catalog.pg_get_function_identity_arguments(p.oid) END)
                FROM pg_catalog.pg_proc p
                WHERE p.pronamespace = 'public'::regnamespace
                  AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.classid = 'pg_catalog.pg_proc'::regclass AND d.objid = p.oid AND d.deptype IN ('e', 'i'))
                UNION ALL
                -- Enum, Domain, Range, Composite und Shell-Typen (deklariert, aber nicht definiert)
                SELECT 6, format('DROP %s IF EXISTS public.%I CASCADE', CASE t.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, t.typname)
                FROM pg_catalog.pg_type t
                WHERE t.typnamespace = 'public'::regnamespace AND (t.typtype IN ('e', 'd', 'r', 'c') OR NOT t.typisdefined)
                  AND (t.typtype <> 'c' OR (SELECT r.relkind FROM pg_catalog.pg_class r WHERE r.oid = t.typrelid) = 'c')
                  AND NOT EXISTS (SELECT 1 FROM erweiterungsobjekt e WHERE e.classid = 'pg_catalog.pg_type'::regclass AND e.objid = t.oid)
                UNION ALL
                -- Alles Übrige im Schema public; pg_identify_object liefert Art und Namen so, wie DROP sie erwartet
                SELECT 7, format('DROP %s IF EXISTS %s CASCADE', upper(i.type), i.identity)
                FROM (
                    SELECT 'pg_catalog.pg_collation'::regclass AS classid, oid AS objid FROM pg_catalog.pg_collation WHERE collnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_conversion'::regclass, oid FROM pg_catalog.pg_conversion WHERE connamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_operator'::regclass, oid FROM pg_catalog.pg_operator WHERE oprnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_opclass'::regclass, oid FROM pg_catalog.pg_opclass WHERE opcnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_opfamily'::regclass, oid FROM pg_catalog.pg_opfamily WHERE opfnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_ts_config'::regclass, oid FROM pg_catalog.pg_ts_config WHERE cfgnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_ts_dict'::regclass, oid FROM pg_catalog.pg_ts_dict WHERE dictnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_ts_parser'::regclass, oid FROM pg_catalog.pg_ts_parser WHERE prsnamespace = 'public'::regnamespace
                    UNION ALL
                    SELECT 'pg_catalog.pg_ts_template'::regclass, oid FROM pg_catalog.pg_ts_template WHERE tmplnamespace = 'public'::regnamespace
                ) o
                CROSS JOIN LATERAL pg_catalog.pg_identify_object(o.classid, o.objid, 0) i
                WHERE NOT EXISTS (SELECT 1 FROM erweiterungsobjekt e WHERE e.classid = o.classid AND e.objid = o.objid)
            ) b;

            FOREACH befehl IN ARRAY befehle LOOP
                EXECUTE befehl;
            END LOOP;
        END
        $entfernen$
        SQL;

    public function __construct(private Connection $verbindung)
    {
    }

    public function sichern(string $datei): void
    {
        [$datenbank, $umgebung] = self::verbindungsdaten($this->verbindung->getParams());

        $this->ausfuehren(self::sicherungsbefehl($datei, $datenbank), $umgebung);
    }

    /**
     * Befehl für die Sicherung. Die Tabelle `sessions` kommt nur als leere Tabelle in den Dump:
     * Eine Session-ID ist bis zu 14 Tage eine gültige Anmeldung (#141), sie gehört weder in ein
     * Backup noch soll eine Wiederherstellung alte Sessions wiederbeleben. Gleiche Regel im
     * Dump vor dem Deploy (bin/deploy.sh).
     *
     * @return list<string>
     */
    public static function sicherungsbefehl(string $datei, string $datenbank): array
    {
        return [
            'pg_dump',
            '--format=custom', // komprimiert, wiederherstellbar mit pg_restore
            '--no-owner',
            '--no-privileges',
            '--exclude-table-data=sessions',
            '--file='.$datei,
            '--dbname='.$datenbank,
        ];
    }

    /**
     * Ersetzt den Inhalt der Datenbank durch den Stand aus dem Dump, ganz oder gar nicht (#158).
     *
     * `pg_restore --clean` entfernt nur, was im Dump steht. Tabellen, Sequenzen und Typen aus
     * Migrationen, die jünger sind als der Dump, blieben sonst stehen, während
     * `doctrine_migration_versions` aus dem Dump diese Migrationen nicht mehr kennt; das nächste
     * `doctrine:migrations:migrate` scheiterte dann an `CREATE TABLE …`. Deshalb entfernt
     * {@see self::ALLES_ENTFERNEN} zuerst alles in den Schemas, danach spielt psql den Dump ein,
     * den pg_restore als SQL liefert.
     *
     * `--clean --if-exists` bleibt trotzdem: Damit ersetzt pg_restore auch die Objekte aus dem
     * Dump, die in keinem Schema liegen und deshalb noch da sind (etwa eine Publikation oder ein
     * Large Object); ohne die Option scheiterte das Einspielen an „already exists“. Solche
     * Objekte, die erst nach dem Dump entstanden sind, bleiben stehen.
     *
     * Entfernen und Einspielen laufen in einer Transaktion, die nur dann ein COMMIT bekommt,
     * wenn pg_restore die ganze Datei lesen konnte. Bricht pg_restore ab (beschädigte Datei) oder
     * scheitert ein Befehl in psql, endet psql ohne COMMIT und PostgreSQL rollt alles zurück.
     * Das SQL geht direkt von pg_restore an psql und landet in keiner Datei.
     */
    public function wiederherstellen(string $datei): void
    {
        [$datenbank, $umgebung] = self::verbindungsdaten($this->verbindung->getParams());

        $pgRestore = new Process([
            'pg_restore',
            '--clean', // ersetzt auch, was ALLES_ENTFERNEN stehen lässt (Objekte außerhalb von Schemas)
            '--if-exists',
            '--no-owner',
            '--no-privileges',
            '--file=-', // SQL auf die Standardausgabe
            $datei,
        ], null, $umgebung, null, self::TIMEOUT_SEKUNDEN);

        $psql = new Process([
            'psql',
            '--no-psqlrc',
            '--quiet',
            '--set=ON_ERROR_STOP=1', // beim ersten Fehler aufhören, ohne COMMIT
            // Von einem Fehler nur die Hauptzeile: DETAIL, QUERY und CONTEXT nennen das SQL und
            // die Zeile aus den Daten des Dumps, an der es scheiterte
            '--set=VERBOSITY=terse',
            '--set=SHOW_CONTEXT=never',
            '--output=/dev/null', // Ergebnisse von SELECT setval(…) usw.; Fehler gehen auf stderr
            '--file=-',
            '--dbname='.$datenbank,
        ], null, $umgebung + ['PGOPTIONS' => '-c client_min_messages=warning'], self::skript($pgRestore), self::TIMEOUT_SEKUNDEN);

        $pgRestoreAbgebrochen = false;
        try {
            $pgRestore->start();
            $psql->run();
        } catch (ProcessException $e) {
            throw new DatenbankdumpFehlgeschlagen(\sprintf('Wiederherstellen: %s', $e->getMessage()), previous: $e);
        } finally {
            // Hat psql vorzeitig aufgehört, wartet pg_restore sonst ewig auf den Abnehmer
            $pgRestoreAbgebrochen = $pgRestore->isRunning();
            $pgRestore->stop(0);
        }

        // Scheitert pg_restore selbst, ist das die Ursache; psql meldet dann höchstens Folgefehler
        // (etwa eine abgeschnittene COPY-Zeile).
        if (!$pgRestoreAbgebrochen && !$pgRestore->isSuccessful()) {
            throw self::fehler($pgRestore, 'pg_restore');
        }
        if (!$psql->isSuccessful()) {
            throw self::fehler($psql, 'psql');
        }
    }

    /**
     * Eingabe für psql: Transaktion öffnen, alles entfernen, das SQL von pg_restore Stück für
     * Stück durchreichen und nur dann COMMIT, wenn pg_restore fehlerfrei zu Ende kam.
     * Öffentlich nur für den Test; $pgRestore muss gestartet sein.
     *
     * @return \Generator<int, string>
     */
    public static function skript(Process $pgRestore): \Generator
    {
        yield "BEGIN;\n".self::ALLES_ENTFERNEN.";\n";

        foreach ($pgRestore->getIterator(Process::ITER_SKIP_ERR) as $teil) {
            yield $teil;
        }

        if (0 === $pgRestore->wait()) {
            yield "\nCOMMIT;\n";
        }
    }

    /**
     * Datenbankname und Umgebungsvariablen (PGHOST, PGPORT, PGUSER, PGPASSWORD) aus den
     * Parametern der Doctrine-Verbindung.
     *
     * @param array<mixed> $parameter
     *
     * @return array{string, array<string, string>}
     */
    public static function verbindungsdaten(array $parameter): array
    {
        $datenbank = $parameter['dbname'] ?? null;
        if (!\is_string($datenbank) || '' === $datenbank) {
            throw new DatenbankdumpFehlgeschlagen('In der Datenbankverbindung fehlt der Datenbankname.');
        }

        $umgebung = [];
        foreach (['host' => 'PGHOST', 'port' => 'PGPORT', 'user' => 'PGUSER', 'password' => 'PGPASSWORD'] as $schluessel => $variable) {
            $wert = $parameter[$schluessel] ?? null;
            if (\is_string($wert) || \is_int($wert)) {
                $umgebung[$variable] = (string) $wert;
            }
        }

        return [$datenbank, $umgebung];
    }

    /**
     * @param list<string>          $befehl
     * @param array<string, string> $umgebung
     */
    private function ausfuehren(array $befehl, array $umgebung): void
    {
        $prozess = new Process($befehl, null, $umgebung, null, self::TIMEOUT_SEKUNDEN);

        try {
            $prozess->run();
        } catch (ProcessException $e) {
            throw new DatenbankdumpFehlgeschlagen(\sprintf('%s: %s', $befehl[0], $e->getMessage()), previous: $e);
        }

        if (!$prozess->isSuccessful()) {
            throw self::fehler($prozess, $befehl[0]);
        }
    }

    /**
     * Nur die Fehlerausgabe: Die Standardausgabe von pg_restore ist der Inhalt der Datenbank.
     * Frei von Daten ist auch die Fehlerausgabe nicht von selbst. psql läuft deshalb mit
     * VERBOSITY=terse und meldet nur die Hauptzeile des Fehlers, ohne SQL und ohne die
     * betroffene Datenzeile. Die Hauptzeile selbst kann bei manchen Fehlern noch einen einzelnen
     * Wert nennen (etwa `invalid input syntax for type integer: "…"`).
     */
    private static function fehler(Process $prozess, string $programm): DatenbankdumpFehlgeschlagen
    {
        $ausgabe = trim($prozess->getErrorOutput());

        return new DatenbankdumpFehlgeschlagen('' !== $ausgabe ? $ausgabe : \sprintf('%s endete mit Code %d', $programm, $prozess->getExitCode() ?? -1));
    }
}
