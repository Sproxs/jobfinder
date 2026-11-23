# Jobfinder – Fortschritt

Stand: 23.11.2026. Symfony-Projekt mit Docker-Setup, `composer check` und CI; Geocoding über Nominatim mit Ortscache.

## Meilensteine

| Meilenstein | Status |
|---|---|
| Konzept Phase 1 | fertig |
| M1 – Fundament | in Arbeit |
| M2 – Erste Quelle | offen |
| M3 – Sichten & Liste | offen |
| M4 – Bewerten | offen |
| M5 – Mehr Quellen | offen |
| M6 – Mails | offen |

## Erledigt

- 23.11.2026: Konzept Phase 1 (`docs/konzept-phase-1.md`)
- 23.11.2026: Glossar (`CONTEXT.md`)
- 23.11.2026: ADR 0001 (Score gegen Kandidatenprofil), ADR 0002 (kein LLM vor den harten Filtern)
- 23.11.2026: Recherche zu den Quellen (`docs/quellen.md`)
- 23.11.2026: Regeln für die Umsetzung (`CLAUDE.md`), Ticket- und PR-Vorlage (`.github/`)
- 23.11.2026: Tickets für M1 und M2 als GitHub Issues
- 23.11.2026: #1 Projekt-Setup: Symfony 7.4, Docker, `composer check`, CI (PR #17)
- 23.11.2026: #3 Geocoding über Nominatim mit Ortscache, Befehl `app:geocode` (PR #18)

## Abweichungen vom Konzept

Kleine Entscheidungen aus PR #17:
- PHP 8.5 (neueste stabile Version, die Symfony 7.4 unterstützt), in `composer.json` (`require` und `config.platform`) und im Dockerfile
- PostgreSQL 18 (`postgres:18-alpine`)
- `app`-Container: PHP-FPM und Nginx in einem Image, gestartet von Supervisor
- Port 8080 auf dem Host (`APP_PORT`)
- Projektordner wird in `app` eingebunden; `www-data` bekommt per Build-Argument die UID/GID des Host-Nutzers (`APP_UID`/`APP_GID`); Konsolenbefehle laufen mit `-u www-data`
- Der Container installiert fehlende Composer-Abhängigkeiten beim Start
- Nginx reicht `HTTP_HOST` als `$host` plus Port aus dem Host-Header weiter, weil Debians `fastcgi_params` den Port verwirft und Symfony sonst absolute URLs ohne Port erzeugt
- Startseite als `StartseiteController` mit Platzhaltertext
- CI hat zwei Jobs: `composer check` direkt auf PHP 8.5 mit Postgres-Service und ein Smoke-Test im gebauten Compose-Setup (Startseite, `doctrine:migrations:status`, `composer check`)

Kleine Entscheidungen aus PR #18:
- Cache-Schlüssel des Ortscache: Anfrage getrimmt, Leerraum zusammengefasst, kleingeschrieben; `anfrage` ist Primärschlüssel (TEXT)
- `GecachterGeocoder` dekoriert `Geocoder`, `NominatimGeocoder` ist die Implementierung dahinter
- Nominatim-Anfragen mit `Accept-Language: de` und 10 s Timeout
- Default-User-Agent in `.env`: App-Name plus Repo-URL, Kontaktadresse in `.env.local`
- `symfony/clock` explizit in `require`
- `composer test` legt vorher die Testdatenbank an und spielt die Migrations ein (`composer test:db`)
- Die Tabelle `messenger_messages` ist aus der Migration entfernt; sie kommt mit dem Messenger-Ticket in M2

Vom PO entschieden (PR #18): Technische Fehler bei Nominatim (Netz, 429/5xx, kaputte Antwort) ergeben „unbekannt“, werden aber nicht gecacht; nur „kein Treffer“ wird dauerhaft gecacht.

## Bekannte Lücken

- Das Docker-Setup ist nur für die Entwicklung gedacht (Quellcode eingebunden, `APP_ENV=dev`). Ein Produktions-Image fehlt noch.
- Antworten der Quellen und Alert-Mails sind nicht live geprüft (`docs/quellen.md`, „Noch nicht verifiziert“). Für die BA ist das das erste Ticket in M2.
- Tickets für M3–M6 sind noch nicht geschrieben.
- Die Nominatim-Drossel gilt pro Prozess. Laufen Worker und Konsolenbefehl gleichzeitig, können es zusammen mehr als 1 Anfrage/s werden (wichtig ab asynchronem Geocoding).
- Einträge mit „kein Treffer“ im Ortscache werden nie neu angefragt.

## Offene Fragen

- Startwerte: Wohnort, Umkreis, Keywords, Mindestgehalt, Funkstille-Tage
- Hosting (lokal vs. VPS) und externes Ziel für Backups
- Postfach für Job-Alerts, SMTP-Anbieter für die Tagesmail
