# Jobfinder

Sammelt laufend Stellenanzeigen aus mehreren Quellen, prüft sie gegen eigene Suchprofile und bewertet die Treffer gegen das eigene Kandidatenprofil.

- Konzept: `docs/konzept-phase-1.md`
- Glossar: `CONTEXT.md`
- Stand: `PROGRESS.md`
- Regeln für die Umsetzung: `CLAUDE.md`

## Voraussetzungen

Docker mit Docker Compose v2. PHP und Composer auf dem Host sind nicht nötig.

## Starten

```bash
docker compose up -d --build
```

Beim ersten Start installiert der `app`-Container die Composer-Abhängigkeiten, das dauert ein paar Minuten (`docker compose logs -f app`). Danach läuft die Startseite unter http://localhost:8080.

| Container | Inhalt |
|---|---|
| `app` | PHP 8.5 (FPM) und Nginx, gestartet von Supervisor; der Projektordner ist nach `/app` eingebunden |
| `worker` | Messenger-Consumer für den Transport `async` (gleiches Image wie `app`) |
| `scheduler` | Arbeitet den Zeitplan aus `src/Schedule.php` ab und reicht fällige Aufgaben an den Worker weiter |
| `db` | PostgreSQL 18, Daten im Volume `db_data` |

Die Datenbank-Backups liegen im Volume `backups` (in den Containern unter `/backups`), siehe „Backups“.

`worker` und `scheduler` starten erst, wenn `app` mit `composer install` fertig ist, und warten dann, bis die Datenbank migriert ist (Log: „Warte auf die Datenbank-Migrationen …“).

Anpassen per Umgebungsvariable beim Start:

- `APP_PORT`: Port auf dem Host (Standard `8080`)
- `APP_UID` / `APP_GID`: deine Nutzer-ID, damit Dateien im Projektordner dir gehören (Standard `1000`). Weicht deine ab: `APP_UID=$(id -u) APP_GID=$(id -g) docker compose up -d --build`

Stoppen mit `docker compose down`. `docker compose down -v` löscht die Datenbank **und die Backups** (beides sind Volumes).

## Konfiguration

`.env` enthält nur Platzhalter. Eigene Werte und Secrets gehören in `.env.local` (wird nicht eingecheckt), zum Beispiel:

```dotenv
APP_SECRET=<zufälliger Wert, z. B. aus: openssl rand -hex 16>
```

Weitere Einstellungen in `.env`:

- `REGISTRIERUNG_SETUP_TOKEN`: Setup-Token für die erste Registrierung. Ist es gesetzt, zeigt die Registrierung, solange es noch keinen Nutzer gibt, ein Feld „Setup-Token“; nur wer das Token kennt, wird der erste Nutzer und damit Admin. Fehlversuche werden gedrosselt (5 pro Minute je IP). Ab dem zweiten Nutzer spielt es keine Rolle mehr. Leer (Standard) = ohne Token, wie lokal üblich. Auf einem öffentlich erreichbaren Server immer in `.env.local` setzen, z. B. mit `openssl rand -hex 24`.
- `BA_VOLL_ABGLEICH_ZEITPLAN`: wann der wöchentliche BA-Voll-Abgleich läuft, englischer Wochentag und Uhrzeit (Standard `saturday 03:00`); muss mindestens eine Stunde vom Backup entfernt liegen, sonst startet der Scheduler nicht
- `HEARTBEAT_PING_URL`: Ping-URL eines Checks bei healthchecks.io (z. B. `https://hc-ping.com/<check-id>`). Der Heartbeat ruft sie alle 5 Minuten per GET auf (Timeout 5 s); bleibt der Ping aus, schickt healthchecks.io eine Mail. Ein fehlgeschlagener Ping wird nicht wiederholt, nur im Log gewarnt (ohne die geheime Check-ID). Leer (Standard) = kein Ping. Die URL ist ein Secret und gehört nur in `.env.local`. Die Statusseite zeigt, ob der Ping eingerichtet ist.
- `BACKUP_ZEITPLAN`: wann das wöchentliche Backup läuft, englischer Wochentag und Uhrzeit (Standard `sunday 03:00`, Zeitzone Europe/Berlin)
- `BACKUP_VERZEICHNIS`: wohin die Dumps geschrieben werden (Standard `/backups`, das Volume `backups`)
- `LEBENSLAUF_PDF_MAX_GROESSE`: Höchstgröße für den Lebenslauf als PDF (Standard `5M`). PHP und Nginx im Container nehmen höchstens 20 MB an (`docker/php/php.ini`, `docker/nginx/default.conf`); für mehr dort mit anheben.

Wer das DB-Passwort ändert, setzt es an zwei Stellen: `POSTGRES_PASSWORD` beim Start von Compose und `DATABASE_URL` in `.env.local`.

## Konsolenbefehle im Container

Befehle laufen als `www-data`, damit neue Dateien die richtige Nutzer-ID haben:

```bash
docker compose exec -u www-data app bin/console <befehl>
docker compose exec -u www-data app composer <befehl>
```

Beispiele:

```bash
docker compose exec -u www-data app bin/console about
docker compose exec -u www-data app bin/console doctrine:migrations:status
docker compose exec -u www-data app bin/console doctrine:migrations:migrate
docker compose exec -u www-data app bin/console jobfinder:passwort-zuruecksetzen <email>
```

Testdaten der BA neu abrufen (braucht Netz, legt anonymisierte Antworten unter `tests/Fixtures/ba/` ab; vor dem Commit von Hand auf Namen durchsehen):

```bash
docker compose exec -u www-data app bin/console app:ba:probe
```

Prüfen, ob sich eine deutschlandweite BA-Abfrage mit mehr als 10.000 Treffern nach den Facetten `befristung` und `berufsfeld` aufteilen lässt (braucht Netz, rund 140 Anfragen, gut zwei Minuten; legt die Antworten unter `tests/Fixtures/ba/aufteilung/` ab, `aufteilung.json` vergleicht die Trefferzahlen; `--was` wählt das Keyword):

```bash
docker compose exec -u www-data app bin/console app:ba:probe-aufteilung
```

Vor dem Commit die Namen in der Facette `arbeitgeber` aller Antworten durch Platzhalter „Arbeitgeber 1“, „Arbeitgeber 2“ … ersetzen und `firma` auf Personennamen durchsehen. Die Facette zählt tausende Firmen, viele mit Inhabernamen, die die automatische Anonymisierung nicht erkennt; `BaFixturesTest` schlägt fehl, solange dort echte Namen stehen.

Regulären BA-Lauf sofort starten (sonst alle 4 Stunden über den Scheduler, `BA_LAUF_INTERVALL`). Ohne Option übernimmt der Worker, mit `--sofort` läuft alles im Befehl und er zeigt pro Abfrage die Zahlen und die Gesamtzahl der Stellen:

```bash
docker compose exec -u www-data app bin/console app:ba:lauf
docker compose exec -u www-data app bin/console app:ba:lauf --sofort
```

Voll-Abgleich der BA sofort starten (sonst wöchentlich über den Scheduler, `BA_VOLL_ABGLEICH_ZEITPLAN`): jede Abfrage ohne Datumsgrenze; Anzeigen, die eine vollständig abgeglichene Abfrage nicht mehr liefert, werden als verschwunden markiert. Abfragen mit mehr als 10.000 Treffern werden dafür in Teilabfragen zerlegt. `--sofort` zeigt zusätzlich, wie viele Anzeigen verschwunden sind und wie viele Teilabfragen es gab:

```bash
docker compose exec -u www-data app bin/console app:ba:voll-abgleich
docker compose exec -u www-data app bin/console app:ba:voll-abgleich --sofort
```

Stellen neu sichten: alle noch ausgeschriebenen Stellen plus alle Treffer ab „Interessant“ gegen die aktiven Suchprofile prüfen. Automatisch passiert das im Worker nach Änderungen an Suchprofil oder Wohnort; nach dem Zuordnen eines BA-Laufs werden die angelegten oder geänderten Stellen gesichtet (bei `--sofort` im Befehl, Zeile „Gesichtet: …“). Ohne Option für alle Jobsuchenden, mit `--email` für einen; die Tabelle zeigt pro Jobsuchendem die Zahl der Sichtungen, neuen Treffer und zurückgefallenen Treffer:

```bash
docker compose exec -u www-data app bin/console app:sichten
docker compose exec -u www-data app bin/console app:sichten --email=du@example.org
```

## Erster Start

Nach `doctrine:migrations:migrate` unter http://localhost:8080/registrieren registrieren. Worker und Scheduler legen danach von selbst los. Der erste Nutzer wird Admin, danach ist die Registrierung zu. Öffnen und schließen lässt sie sich unter „Einstellungen“.

## Worker und Scheduler

Alle Pipeline-Schritte laufen als Messages über den Doctrine-Transport `async` (Tabelle `messenger_messages`). Der Scheduler schickt alle 5 Minuten einen Heartbeat an den Worker alle 4 Stunden einen regulären BA-Lauf und samstags um 3 Uhr den BA-Voll-Abgleich; den Zeitpunkt zeigt die Statusseite (http://localhost:8080/status), zusammen mit den letzten Quellenläufen und der Zahl der fehlgeschlagenen Messages.

Logs ansehen:

```bash
docker compose logs -f worker              # verarbeitete Messages, Fehler, Wiederholungen
docker compose logs -f scheduler           # fällige Aufgaben aus dem Zeitplan
docker compose exec -u www-data app bin/console debug:scheduler   # Zeitplan mit nächstem Lauf
docker compose exec -u www-data app bin/console messenger:stats   # wartende Messages je Transport
```

Ausführlicher steht alles in `var/log/dev.log`.

Scheitert eine Message, wiederholt der Worker sie dreimal (nach 1 s, 2 s und 4 s). Danach landet sie im Failure-Transport `failed`:

```bash
docker compose exec -u www-data app bin/console messenger:failed:show            # Liste
docker compose exec -u www-data app bin/console messenger:failed:show <id> -vv   # eine Message mit Fehler und Stacktrace
docker compose exec -u www-data app bin/console messenger:failed:retry           # alle erneut ausführen, mit Rückfrage je Message
docker compose exec -u www-data app bin/console messenger:failed:retry <id> --force
docker compose exec -u www-data app bin/console messenger:failed:remove <id>     # verwerfen
```

`messenger:failed:retry` führt die Message im aufrufenden Prozess aus, nicht im Worker. Scheitert sie wieder, bleibt sie im Failure-Transport.

Worker und Scheduler halten den Code im Speicher. Nach Codeänderungen neu starten:

```bash
docker compose restart worker scheduler
```

Sonst beenden sie sich nach einer Stunde (oder 256 MB Speicher) und Docker startet sie neu. Bei `docker compose stop` schließt der Worker die laufende Message noch ab.

## Backups

Der Scheduler sichert die Datenbank einmal pro Woche (Standard Sonntag 03:00, `BACKUP_ZEITPLAN`) mit `pg_dump` im komprimierten Custom-Format nach `/backups/jobfinder-<Datum>-<Uhrzeit>.dump` (Volume `backups`). Die letzten 4 Dumps bleiben, ältere löscht das nächste erfolgreiche Backup. Ein fehlgeschlagenes Backup löscht nichts. Die Statusseite zeigt das letzte Backup und warnt, wenn es fehlgeschlagen oder älter als 8 Tage ist.

Die Dumps liegen auf demselben Rechner wie die Datenbank. Sie helfen gegen Fehlbedienung, nicht gegen einen Plattenschaden. Ein externes Ziel kommt mit der Hosting-Entscheidung.

Sofort sichern (z. B. vor einem Update):

```bash
docker compose exec -u www-data app bin/console app:backup
```

Vorhandene Backups ansehen:

```bash
docker compose exec -u www-data app bin/console app:backup:wiederherstellen
```

Wiederherstellen ersetzt den **gesamten** Inhalt der Datenbank durch den Stand des Backups. Alles, was danach dazukam, ist weg, auch die Protokolle dieses und späterer Backups auf der Statusseite (die Dateien selbst bleiben):

```bash
docker compose stop worker scheduler
docker compose exec -u www-data app bin/console app:backup:wiederherstellen jobfinder-2026-11-29-030000.dump
docker compose exec -u www-data app bin/console doctrine:migrations:migrate
docker compose start worker scheduler
```

Der Befehl fragt vorher nach (ohne Rückfrage: `--force`). Er spielt den Dump in einer Transaktion ein: Scheitert er, bleibt die Datenbank, wie sie war. `doctrine:migrations:migrate` danach bringt ein älteres Backup auf den Stand des Codes. Statt eines Namens aus `/backups` geht auch ein Pfad zu einer Dump-Datei im Container.

Einen Dump vom Host holen oder dorthin kopieren:

```bash
docker compose cp app:/backups/jobfinder-2026-11-29-030000.dump .
docker compose cp jobfinder-2026-11-29-030000.dump app:/backups/
```

## Prüfen

```bash
docker compose exec -u www-data app composer check
```

Die Tests legen beim Start die Test-Datenbank (`jobfinder_test`) an und migrieren sie; jeder Test leert die Tabellen vorher.

`composer check` führt nacheinander aus:

- `composer test`: PHPUnit
- `composer phpstan`: PHPStan, Level max, mit Symfony- und Doctrine-Extension
- `composer cs`: PHP-CS-Fixer mit `@Symfony` (nur prüfen; beheben mit `composer cs:fix`)

Die CI (`.github/workflows/ci.yml`) führt `composer check` auf jedem PR und auf `main` aus, einmal direkt auf PHP 8.5 mit Postgres-Service und einmal im gebauten Docker-Compose-Setup.
