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
| `db` | PostgreSQL 18, Daten im Volume `db_data` |

Anpassen per Umgebungsvariable beim Start:

- `APP_PORT`: Port auf dem Host (Standard `8080`)
- `APP_UID` / `APP_GID`: deine Nutzer-ID, damit Dateien im Projektordner dir gehören (Standard `1000`). Weicht deine ab: `APP_UID=$(id -u) APP_GID=$(id -g) docker compose up -d --build`

Stoppen mit `docker compose down`, Datenbank mitlöschen mit `docker compose down -v`.

## Konfiguration

`.env` enthält nur Platzhalter. Eigene Werte und Secrets gehören in `.env.local` (wird nicht eingecheckt), zum Beispiel:

```dotenv
APP_SECRET=<zufälliger Wert, z. B. aus: openssl rand -hex 16>
```

Weitere Einstellungen in `.env`:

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

## Erster Start

Nach `doctrine:migrations:migrate` unter http://localhost:8080/registrieren registrieren. Der erste Nutzer wird Admin, danach ist die Registrierung zu. Öffnen und schließen lässt sie sich unter „Einstellungen“.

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
