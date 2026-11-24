# Jobfinder – Fortschritt

Stand: 24.11.2026. Symfony-Projekt mit Docker-Setup, `composer check` und CI. Registrierung, Login und Admin-Schalter „Registrierung offen/zu“, Geocoding über Nominatim mit Ortscache sowie Kandidatenprofil (Lebenslauf und Prioritäten als Text) mit geocodiertem Wohnort laufen; noch keine Stellen, Quellen oder Suchprofile.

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
- 23.11.2026: #2 Registrierung, Login und Admin-Schalter (PR #20)
- 24.11.2026: #19 CI: Composer-Cache für den Docker-Smoke-Test (PR #21)
- 24.11.2026: #4 Kandidatenprofil und Wohnort (PR #<nr>)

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
- CI hat zwei Jobs: `composer check` direkt auf PHP 8.5 mit Postgres-Service und ein Smoke-Test im gebauten Compose-Setup (`doctrine:migrations:migrate`, Anmeldeseite, `composer check`)

Kleine Entscheidungen aus PR #21 (#19):
- Der Smoke-Test der CI nutzt einen Composer-Cache (`actions/cache`, Schlüssel `composer-docker-<Hash von composer.lock>`). Das Override `.github/ci/compose.ci.yaml` hängt das Cache-Verzeichnis des Runners als `/tmp/composer/cache` in den `app`-Container; geladen wird es nur in der CI über `COMPOSE_FILE`. Lokal ändert sich nichts.
- `vendor/` wird auf dem Runner weiterhin nicht installiert, der Entrypoint installiert selbst. Ein CI-Schritt bricht ab, wenn bei exaktem Cache-Treffer trotzdem `Downloading`-Zeilen im Log des Containers stehen.

Entscheidungen des Nutzers aus PR #20 (im Konzept § 4.1 nachgezogen):
- Passwort mindestens 12 Zeichen, sonst keine Regeln
- Login-Drosselung mit `symfony/rate-limiter` (neue Produktions-Abhängigkeit): 5 Fehlversuche pro Minute je E-Mail und IP

Kleine Entscheidungen aus PR #20:
- Fehlt die Einstellung `registrierung_offen`, gilt die Registrierung als offen (sonst könnte sich niemand als Erster registrieren). Gespeichert wird `'1'`/`'0'`.
- `Einstellung` hat `schluessel` als Primärschlüssel, ohne eigene ID
- E-Mail-Adressen werden getrimmt und klein gespeichert; Login und Eindeutigkeit sind dadurch unabhängig von Groß/Kleinschreibung
- Die erste Registrierung sperrt die Tabelle `jobsuchender` in einer Transaktion, damit zwei gleichzeitige Registrierungen nicht beide Admin werden
- Nach der Registrierung ist man direkt angemeldet
- Routen: `/anmelden`, `/abmelden` (nur POST mit CSRF), `/registrieren`, `/einstellungen`; Konsolenbefehl `jobfinder:passwort-zuruecksetzen <email>`
- Die Einstellungsseite sehen alle Angemeldeten (dort kommen in M6 die Tagesmail-Einstellungen hin); den Schalter sehen und benutzen nur Admins. Nicht-Admins bekommen beim Schalten 403, ein ungültiges CSRF-Token auch 403.
- Die Startseite erfordert jetzt eine Anmeldung; der Docker-Smoke-Test der CI migriert deshalb zuerst die Datenbank und prüft dann `/anmelden` (ersetzt den Schritt `doctrine:migrations:status`)
- Standardsprache `de` (`framework.default_locale`), damit Security-Meldungen deutsch sind
- Tests legen die Test-Datenbank in `tests/bootstrap.php` an und migrieren sie; der Trait `TestzustandZuruecksetzen` leert vor jedem Test alle Tabellen und den Rate-Limiter-Cache (keine neue Dev-Abhängigkeit)
- Schlichtes eigenes CSS in `assets/styles/app.css`, ohne Framework

Kleine Entscheidungen aus PR #18:
- Cache-Schlüssel des Ortscache: Anfrage getrimmt, Leerraum zusammengefasst, kleingeschrieben; `anfrage` ist Primärschlüssel (TEXT)
- `GecachterGeocoder` dekoriert `Geocoder`, `NominatimGeocoder` ist die Implementierung dahinter
- Nominatim-Anfragen mit `Accept-Language: de` und 10 s Timeout
- Default-User-Agent in `.env`: App-Name plus Repo-URL, Kontaktadresse in `.env.local`
- `symfony/clock` explizit in `require`
- `composer test` legt vorher die Testdatenbank an und spielt die Migrations ein (`composer test:db`)
- Die Tabelle `messenger_messages` ist aus der Migration entfernt; sie kommt mit dem Messenger-Ticket in M2

Kleine Entscheidungen aus PR #<nr> (#4):
- Seite unter `/kandidatenprofil` ohne ID in der Route; sie zeigt immer das Profil des angemeldeten Jobsuchenden. Link „Kandidatenprofil“ in der Navigation.
- Das `Kandidatenprofil` entsteht beim ersten Speichern, vorher gibt es keine Zeile; `geaendert_am` ist deshalb Pflicht. Lebenslauf und Prioritäten sind `TEXT` ohne Längengrenze, der Wohnort höchstens 255 Zeichen.
- Laden und Speichern laufen über den Service `KandidatenprofilBearbeitung`. Der Wohnort wird bei jedem Speichern neu über den `Geocoder` aufgelöst (meist aus dem Ortscache), Leerraum zusammengefasst gespeichert. Ein leerer Wohnort löscht Label und Koordinaten.
- Anzeige: aufgelöst „Gefunden: <Eingabe> (lat, lon)“ mit Link „auf der Karte prüfen“ (OpenStreetMap), sonst „Ort nicht gefunden“. Bei einem technischen Fehler des Geocoders kommt zusätzlich ein Fehlerhinweis, später noch einmal zu speichern. Einen Anzeigenamen liefert der Geocoder nicht.
- Flash-Meldungen vom Typ `fehler` in `base.html.twig`; CSS für Textfelder und `.hinweis.warnung`
- Test-Helfer `App\Tests\GeocoderAttrappe`; Controller-Tests ersetzen den `Geocoder` im Test-Container (Kernel ohne Neustart zwischen den Anfragen)

Vom PO entschieden (PR #18): Technische Fehler bei Nominatim (Netz, 429/5xx, kaputte Antwort) ergeben „unbekannt“, werden aber nicht gecacht; nur „kein Treffer“ wird dauerhaft gecacht.

## Bekannte Lücken

- Das Docker-Setup ist nur für die Entwicklung gedacht (Quellcode eingebunden, `APP_ENV=dev`). Ein Produktions-Image fehlt noch.
- Antworten der Quellen und Alert-Mails sind nicht live geprüft (`docs/quellen.md`, „Noch nicht verifiziert“). Für die BA ist das das erste Ticket in M2.
- Tickets für M3–M6 sind noch nicht geschrieben.
- Die Nominatim-Drossel gilt pro Prozess. Laufen Worker und Konsolenbefehl gleichzeitig, können es zusammen mehr als 1 Anfrage/s werden (wichtig ab asynchronem Geocoding).
- Einträge mit „kein Treffer“ im Ortscache werden nie neu angefragt.
- Die Tabelle `messenger_messages` für den Doctrine-Transport des Messengers fehlt noch (`auto_setup=0`). `doctrine:schema:validate` meldet deshalb „nicht synchron“, und `doctrine:migrations:diff` schlägt sie jedes Mal vor. Sie kommt mit dem ersten Ticket, das den Messenger nutzt.
- Admin-Rechte lassen sich nur über die Datenbank vergeben oder entziehen; eine Nutzerverwaltung gibt es nicht.
- Der Wohnort wird beim Speichern synchron geocodiert. Ist der Ort nicht im Ortscache und hängt Nominatim, wartet das Speichern bis zu 10 s (Timeout).
- Lebenslauf nur als Text; der PDF-Upload kommt mit #5.

## Offene Fragen

- Startwerte: Wohnort, Umkreis, Keywords, Mindestgehalt, Funkstille-Tage
- Hosting (lokal vs. VPS) und externes Ziel für Backups
- Postfach für Job-Alerts, SMTP-Anbieter für die Tagesmail
