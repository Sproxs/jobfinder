# Jobfinder – Fortschritt

Stand: 25.11.2026. Symfony-Projekt mit Docker-Setup, `composer check` und CI. Registrierung, Login und Admin-Schalter „Registrierung offen/zu“, Geocoding über Nominatim mit Ortscache, Kandidatenprofil (Lebenslauf als Text oder aus einem PDF, Prioritäten als Text) mit geocodiertem Wohnort sowie Suchprofile (anlegen, bearbeiten, (de)aktivieren, löschen; Ort geocodiert) laufen. Messenger (Doctrine-Transport, Wiederholungen, Failure-Transport) und Scheduler laufen in eigenen Containern `worker` und `scheduler`, mit Heartbeat alle 5 Minuten; die Statusseite zeigt Quellenläufe, fehlgeschlagene Messages und den letzten Heartbeat. Noch keine Stellen oder Quellen, Suchprofile wirken noch nicht.

## Meilensteine

| Meilenstein | Status |
|---|---|
| Konzept Phase 1 | fertig |
| M1 – Fundament | in Arbeit |
| M2 – Erste Quelle | in Arbeit |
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
- 24.11.2026: #4 Kandidatenprofil und Wohnort (PR #22)
- 24.11.2026: #5 Lebenslauf als PDF hochladen (PR #23)
- 24.11.2026: #6 Suchprofile verwalten (PR #25)
- 25.11.2026: #8 Messenger, Scheduler und Statusseite (PR #28)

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

Kleine Entscheidungen aus PR #22 (#4):
- Seite unter `/kandidatenprofil` ohne ID in der Route; sie zeigt immer das Profil des angemeldeten Jobsuchenden. Link „Kandidatenprofil“ in der Navigation.
- Das `Kandidatenprofil` entsteht beim ersten Speichern, vorher gibt es keine Zeile; `geaendert_am` ist deshalb Pflicht. Lebenslauf und Prioritäten sind `TEXT` ohne Längengrenze, der Wohnort höchstens 255 Zeichen.
- Laden und Speichern laufen über den Service `KandidatenprofilBearbeitung`. Der Wohnort wird bei jedem Speichern neu über den `Geocoder` aufgelöst (meist aus dem Ortscache), Leerraum zusammengefasst gespeichert. Ein leerer Wohnort löscht Label und Koordinaten.
- Anzeige: aufgelöst „Gefunden: <Eingabe> (lat, lon)“ mit Link „auf der Karte prüfen“ (OpenStreetMap), sonst „Ort nicht gefunden“. Bei einem technischen Fehler des Geocoders kommt zusätzlich ein Fehlerhinweis, später noch einmal zu speichern. Einen Anzeigenamen liefert der Geocoder nicht.
- Flash-Meldungen vom Typ `fehler` in `base.html.twig`; CSS für Textfelder und `.hinweis.warnung`
- Test-Helfer `App\Tests\GeocoderAttrappe`; Controller-Tests ersetzen den `Geocoder` im Test-Container (Kernel ohne Neustart zwischen den Anfragen)

Kleine Entscheidungen aus PR #23 (#5):
- Ablauf: Formular „Lebenslauf als PDF“ als eigene Karte unter dem Kandidatenprofil → „PDF lesen“ zeigt die Seite „Lebenslauf aus PDF übernehmen“ mit dem Text in einem Textfeld → „Übernehmen“ ersetzt nur den Lebenslauf (`KandidatenprofilBearbeitung::lebenslaufErsetzen`), Prioritäten und Wohnort bleiben, kein neues Geocoding. „Abbrechen“ führt ohne Änderung zurück. Fehler (keine Datei, kein PDF, zu groß, kein Text, nicht lesbar) kommen als Flash-Meldung auf der Profilseite.
- Routen `POST /kandidatenprofil/lebenslauf-pdf` und `POST /kandidatenprofil/lebenslauf-uebernehmen`; das Upload-Formular läuft ohne Turbo (`data-turbo="false"`), weil die Bestätigungsseite direkt auf den POST antwortet.
- Der Text zwischen Upload und Übernehmen steckt nur im Formular der Bestätigungsseite, nicht in der Session. Die hochgeladene Datei bleibt die temporäre Datei von PHP und wird nie verschoben.
- Höchstgröße über die Umgebungsvariable `LEBENSLAUF_PDF_MAX_GROESSE` (Schreibweise wie Symfonys File-Constraint, Standard `5M`). PHP (`upload_max_filesize = 20M`, `post_max_size = 21M`) und Nginx (`client_max_body_size 21m`) nehmen im Container bis 20 MB an.
- PDF-Erkennung über den MIME-Typ (`application/pdf`, per fileinfo), nicht über die Dateiendung.
- Services `PdfTextExtraktion` (pdfparser ohne Bildinhalte, wirft `PdfOhneText` bzw. `PdfNichtLesbar`) und `Textbereinigung` (Zeilenenden vereinheitlichen, Steuerzeichen entfernen, Leerraum zusammenfassen, höchstens eine Leerzeile am Stück, ungültiges UTF-8 ersetzen)
- Beschädigte oder verschlüsselte PDFs ergeben „konnte nicht gelesen werden“ und eine Warnung im Log
- Synthetische Test-PDFs in `tests/Fixtures/lebenslauf/` (Text, nur Bild, kaputt), von Hand erzeugt, ohne echte Personendaten

Kleine Entscheidungen aus PR #25 (#6):
- Ort ist Pflicht, außer beim Remote-Modus „nur remote“; ein Umkreis (> 0 km) ist Pflicht, sobald ein Ort angegeben ist. Ohne Ort speichert das Suchprofil keinen Umkreis (auch wenn einer eingegeben war). Im Konzept § 4.2 nachgezogen.
- Ein Ort, den der Geocoder nicht findet, wird trotzdem gespeichert (ohne Koordinaten, mit Warnung „Ort nicht gefunden“), wie beim Wohnort. Bei einem technischen Fehler kommt zusätzlich der Hinweis, später noch einmal zu speichern.
- Ist der Ort unverändert und schon aufgelöst, fragt das Speichern den Geocoder nicht erneut, damit ein Ausfall die Koordinaten nicht löscht.
- Listen (Keywords, Ausschluss-Keywords, ausgeschlossene Firmen und Branchen): ein Eintrag pro Zeile; Ränder abgeschnitten, Leerraum zusammengefasst, Leerzeilen und Dubletten (ohne Groß/klein, der erste bleibt) entfernt (`Listeneingabe`). Kommas gehören zum Eintrag. Gespeichert als JSON-Spalten, je Eintrag höchstens 255 Zeichen.
- Neue Suchprofile sind aktiv, Remote-Modus „egal“, „Vermittlerstellen ausschließen“ aus. `remote_modus` als PHP-Enum `RemoteModus` (VARCHAR(20)); Mindestgehalt als ganze Euro (`INT`, leer = keins), Umkreis als ganze km.
- Löschen ist endgültig, mit Rückfrage im Browser (`data-turbo-confirm`). (De)aktivieren setzt `geaendert_am` wie jede andere Änderung.
- Routen: `/suchprofile` (Liste, nach Name sortiert), `/suchprofile/neu`, `/suchprofile/{id}/bearbeiten`, `POST /suchprofile/{id}/umschalten`, `POST /suchprofile/{id}/loeschen` (beide mit CSRF, ungültiges Token → 403). Fremde Suchprofile ergeben 404. Link „Suchprofile“ in der Navigation.
- Formulardaten laufen über `SuchprofilAngaben` (Validierungsregeln), gespeichert über den Service `SuchprofilBearbeitung`

Kleine Entscheidungen aus PR #28 (#8):
- Neue Produktions-Abhängigkeit `symfony/scheduler` (im Ticket genannt). Zeitplan in `src/Schedule.php` (`#[AsSchedule]`, Zeitplan `default`), zustandsbehaftet über `cache.app`; verpasste Läufe werden nur einmal nachgeholt.
- Der Scheduler führt Aufgaben nicht selbst aus: Er reicht sie als `RedispatchMessage` ausdrücklich an den Transport `async` weiter, der Worker verarbeitet sie. So gelten Wiederholungen und Failure-Transport auch für zeitgesteuerte Aufgaben. (Ohne Transportnamen verarbeitet der Scheduler die Message selbst, das Routing greift dann nicht; `ScheduleTest` prüft das.)
- Heartbeat (`App\Message\Heartbeat`) alle 5 Minuten; der Worker schreibt den Zeitpunkt (ISO 8601 mit Zeitzone) in die Einstellung `scheduler_heartbeat`, statt in eine eigene Tabelle. Die Statusseite warnt, wenn er älter als 15 Minuten ist oder fehlt.
- Wiederholungen: 3 Versuche nach 1 s, 2 s, 4 s (Werte aus dem Flex-Rezept, `delay` jetzt ausdrücklich), danach Transport `failed`. In der Testumgebung ohne Wartezeit.
- Tabelle `messenger_messages` per Migration (zusammen mit `quellen_lauf`); `auto_setup=0` bleibt. Postgres LISTEN/NOTIFY braucht keinen Trigger, der Transport schickt `pg_notify` beim Senden selbst.
- `QuellenLauf.quelle` ist vorerst ein String (höchstens 50 Zeichen, z. B. `ba`); ein Enum für Quellen kommt mit den Adaptern. `art` ist das Enum `QuellenLaufArt` (`regulaer`, `voll_abgleich`), `abfrage` ein lesbarer Text oder leer. Ein Lauf ist offen, bis `beenden()` ihn abschließt; ein Lauf mit Fehler ist nie vollständig. Index auf `gestartet`.
- Statusseite `/status` für alle Angemeldeten (die Daten sind global), Link „Status“ in der Navigation. Sie zeigt die letzten 50 Quellenläufe, neueste zuerst; offene Läufe als „läuft oder abgebrochen“. Breiteres Layout über den Block `inhalt_klasse` in `base.html.twig`.
- Container `worker` und `scheduler` nutzen das Image von `app` (`jobfinder-app`) und starten über `docker/consume.sh` (`jobfinder-consume <transport>`) als `www-data`: erst warten, bis `doctrine:migrations:up-to-date` passt, dann `messenger:consume -vv --time-limit=3600 --memory-limit=256M`, `restart: unless-stopped`. Sie starten erst, wenn `app` healthy ist; `app` hat dafür einen Healthcheck (Composer-Installation samt Skripten fertig).
- PHP-Erweiterung `pcntl` im Image, damit der Worker bei `docker compose stop` die laufende Message noch abschließt.
- CI-Smoke-Test: `--wait-timeout 600` (wartet jetzt auf den Healthcheck statt einer eigenen Schleife), neuer Schritt prüft, dass `worker` und `scheduler` konsumieren, ohne Neustart, und der Heartbeat im Zeitplan steht.
- Der Konsolen-Handler von Monolog (dev) zeigt keine Deprecations mehr, damit die Logs von `worker` und `scheduler` lesbar bleiben; in `var/log/dev.log` stehen sie weiter.
- `TestzustandZuruecksetzen` leert zusätzlich `messenger_messages`. Ein Test-Handler, der immer scheitert, ist nur in der Testumgebung registriert (`config/services.yaml`, `when@test`).

Vom PO entschieden (PR #18): Technische Fehler bei Nominatim (Netz, 429/5xx, kaputte Antwort) ergeben „unbekannt“, werden aber nicht gecacht; nur „kein Treffer“ wird dauerhaft gecacht.

## Bekannte Lücken

- Das Docker-Setup ist nur für die Entwicklung gedacht (Quellcode eingebunden, `APP_ENV=dev`). Ein Produktions-Image fehlt noch.
- Antworten der Quellen und Alert-Mails sind nicht live geprüft (`docs/quellen.md`, „Noch nicht verifiziert“). Für die BA ist das das erste Ticket in M2.
- Tickets für M3–M6 sind noch nicht geschrieben.
- Die Nominatim-Drossel gilt pro Prozess. Laufen Worker und Konsolenbefehl gleichzeitig, können es zusammen mehr als 1 Anfrage/s werden (wichtig ab asynchronem Geocoding).
- Einträge mit „kein Treffer“ im Ortscache werden nie neu angefragt.
- Quellenläufe werden nie gelöscht; die Tabelle `quellen_lauf` wächst mit jedem Lauf.
- Fehlgeschlagene Messages lassen sich nur per Konsole ansehen und erneut ausführen, nicht auf der Statusseite.
- Auf der Statusseite fehlen noch letztes Backup (#16), LLM-Verbrauch (M4) und unverarbeitete Mails (M6).
- Worker und Scheduler laden geänderten Code erst nach einem Neustart (`docker compose restart worker scheduler`) oder spätestens nach einer Stunde.
- Der Zustand des Zeitplans liegt in `cache.app`; `cache:clear` setzt ihn zurück, der Zeitplan beginnt dann neu.
- Admin-Rechte lassen sich nur über die Datenbank vergeben oder entziehen; eine Nutzerverwaltung gibt es nicht.
- Der Wohnort wird beim Speichern synchron geocodiert. Ist der Ort nicht im Ortscache und hängt Nominatim, wartet das Speichern bis zu 10 s (Timeout).
- Kein OCR: Gescannte PDFs ohne Textebene werden abgelehnt, der Lebenslauf muss dann als Text eingefügt werden.
- Bei PDFs mit Spalten oder Tabellen kann der Text in anderer Reihenfolge ankommen (nur mit synthetischem PDF getestet); nachbessern geht von Hand auf der Bestätigungsseite.
- Suchprofile wirken noch nicht: Abfragen an die Quellen (#12), Sichten und neues Sichten bei Änderungen sowie der Testlauf kommen in M2/M3.
- `composer audit` meldet Sicherheitshinweise für `twig/twig` < 3.31.1 (überwiegend Sandbox, die die App nicht nutzt; einer zum Autoescaping). Das Update steht aus.

## Offene Fragen

- Startwerte: Wohnort, Umkreis, Keywords, Mindestgehalt, Funkstille-Tage
- Hosting (lokal vs. VPS) und externes Ziel für Backups
- Postfach für Job-Alerts, SMTP-Anbieter für die Tagesmail
