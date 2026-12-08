# Jobfinder – Fortschritt

Stand: 08.12.2026. Symfony-Projekt mit Docker-Setup, `composer check` und CI. Registrierung, Login und Admin-Schalter „Registrierung offen/zu“ (mit gesetztem `REGISTRIERUNG_SETUP_TOKEN` verlangt die erste Registrierung das Setup-Token, Fehlversuche gedrosselt), Geocoding über Nominatim mit Ortscache, Kandidatenprofil (Lebenslauf als Text oder aus einem PDF, Prioritäten als Text) mit geocodiertem Wohnort sowie Suchprofile (anlegen, bearbeiten, (de)aktivieren, löschen; ohne eigenen Ort, Umkreis um den Wohnort, bei „nur remote“ ohne Umkreis) laufen; ohne gefundenen Wohnort weist die Seite Suchprofile darauf hin, dass deutschlandweit abgefragt wird. Die BA-Jobsuche ist live geprüft, echte Antworten liegen anonymisiert als Testdaten vor (`app:ba:probe`). Messenger (Doctrine-Transport, Wiederholungen, Failure-Transport) und Scheduler laufen in eigenen Containern `worker` und `scheduler`, mit Heartbeat alle 5 Minuten; ist `HEARTBEAT_PING_URL` gesetzt, pingt der Heartbeat danach healthchecks.io (Fehlschläge nur gewarnt). Die Statusseite zeigt Quellenläufe, fehlgeschlagene Messages, den letzten Heartbeat und ob der Ping eingerichtet ist. Stellen, Orte von Stellen und Anzeigen sind im Datenmodell; Firma und Titel werden normalisiert und ergeben den Fingerprint. Eine normalisierte Anzeige wird einer Stelle zugeordnet (gleiche Quelle + externe ID, sonst Fingerprint innerhalb von 90 Tagen) oder legt eine neue an; verschwundene Anzeigen lassen sich markieren, eine Stelle ohne aktive Anzeige ist dann nicht mehr ausgeschrieben. Aus den Vergütungsfeldern einer BA-Anzeige wird ein Gehalt gelesen (Spanne oder Festgehalt, Stundenlohn hochgerechnet, sonst unbekannt). Aus den aktiven Suchprofilen entstehen BA-Abfragen (eine pro Suchprofil und Keyword mit dem Wohnort als `wo` und dem Umkreis des Suchprofils; „nur remote“ und Jobsuchende ohne gefundenen Wohnort deutschlandweit; identische zusammengelegt), und die BA-Suche blättert eine Abfrage seitenweise durch und meldet, ob das Ergebnis vollständig ist. Für neue BA-Anzeigen werden die Details geholt (gedrosselt, nicht mehr vorhandene Anzeigen werden übersprungen und gezählt), und jede BA-Anzeige wird samt Gehalt, Arbeitsmodell, Vermittlerstelle und allen Orten in das gemeinsame Schema der Zuordnung übersetzt. Die Datenbank wird wöchentlich per `pg_dump` ins Volume `backups` gesichert (die letzten 4 bleiben, Protokoll als `BackupLauf`, letztes Backup auf der Statusseite); `app:backup` sichert sofort, `app:backup:wiederherstellen` spielt ein Backup zurück. Ist Google Drive eingerichtet (`BACKUP_DRIVE_*` in `.env.local`, erzeugt von `bin/wizard-drive.sh`), spiegelt rclone (feste Version im Image) nach jedem erfolgreichen Backup die wöchentlichen Dumps in ein crypt-Remote in Drive (Inhalt und Dateinamen verschlüsselt, dort bleiben die letzten 4); das Ergebnis steht am `BackupLauf` und auf der Statusseite, `app:backup:aus-drive` holt ein Backup entschlüsselt zurück. Der reguläre BA-Lauf startet im Scheduler alle 4 Stunden (einstellbar) und läuft über Messages im Worker: Abfragen bauen, Suche je Abfrage, Details holen und normalisieren, Zuordnen; pro Abfrage entsteht ein `QuellenLauf` (Art „regulär“) mit Zählern, vollständig ja/nein und Fehler, und `veroeffentlichtseit` zählt ab dem letzten erfolgreichen Lauf derselben Abfrage. `app:ba:lauf` startet einen Lauf sofort (`--sofort` direkt im Befehl mit Ergebnistabelle); live gegen die BA geprüft. Einmal pro Woche (Standard Samstag 03:00, `BA_VOLL_ABGLEICH_ZEITPLAN`) läuft der BA-Voll-Abgleich: jede Abfrage ohne Datumsgrenze bis zur 10.000er-Grenze, neue Anzeigen wie im regulären Lauf; nach einem vollständigen Abgleich werden Anzeigen der Abfrage, die fehlen und seit dem Start kein Lauf gesehen hat, als verschwunden markiert (Zahl im `QuellenLauf`, Art „Voll-Abgleich“). Welche Anzeigen zu welcher Abfrage gehören, merken sich alle BA-Läufe in `AbfrageAnzeige`. `app:ba:voll-abgleich` startet ihn sofort. Abfragen mit mehr als 10.000 Treffern zerlegt der Voll-Abgleich nach den Facetten `befristung` und `berufsfeld` in Teilabfragen (live geprüft mit `app:ba:probe-aufteilung`); vollständig sind sie nur, wenn die Teilabfragen zusammen alle Treffer abdecken. Pro Jobsuchendem und Stelle gibt es eine Sichtung: Sie prüft das Ortskriterium nach Remote-Modus (Umkreis um den Wohnort, außerhalb nur „remote“, bei „nur remote“ auch „Homeoffice möglich“; ohne Wohnort entfällt es außer bei „nur remote“, eine Stelle ohne Koordinaten gilt als im Umkreis), Keywords (Titel oder Beschreibung, auch mitten im Wort, ohne Groß/klein, Mehrwort als Phrase) Ausschluss-Keywords (nur im Titel), Mindestgehalt (bei einer Spanne der obere Wert, ein hochgerechneter Stundenlohn zählt, unbekannt lässt durch), Vermittlerstellen (nur wenn das Suchprofil sie ausschließt: Kennzeichen der Quelle oder ein Textmuster aus `config/vermittler_textmuster.yaml` in Beschreibung oder Firma) sowie ausgeschlossene Firmen (normalisiert wie beim Fingerprint) und Branchen aller aktiven Suchprofile, speichert die Entfernung (Luftlinie vom Wohnort zum nächstgelegenen Ort mit Koordinaten) und speichert bestandene Suchprofile und Filtergründe pro gescheitertem Suchprofil; Treffer haben einen Bewerbungsstand (sieben Stände) mit Verlauf und folgen den Regeln beim neuen Sichten (Treffer bei „Neu“ fallen zurück, ab „Interessant“ oder manuell aufgenommen bleiben sie). `app:sichten [--email=…]` sichtet alle noch ausgeschriebenen Stellen plus alle Treffer ab „Interessant“; dasselbe neue Sichten läuft automatisch über den Worker, sobald der Jobsuchende ein Suchprofil anlegt, ändert, (de)aktiviert oder löscht oder sein Wohnort sich ändert (die Meldung nach dem Speichern sagt es). Nach dem Zuordnen eines BA-Laufs (regulär und Voll-Abgleich) werden die Stellen, die die Zuordnung angelegt oder geändert hat (Anzeige zugeordnet, Ort oder Angabe ergänzt, wieder ausgeschrieben), automatisch für alle Jobsuchenden mit aktivem Suchprofil gesichtet: als Message `StellenSichten` im Worker, bei `--sofort` direkt im Befehl; live gegen die BA geprüft. Im Formular eines Suchprofils zeigt der Testlauf, welche noch ausgeschriebenen Stellen mit den (auch ungespeicherten) Angaben durchkämen (höchstens 50, nächstgelegene zuerst) und woran die übrigen scheitern (gruppiert nach Kriterium mit Anzahl und bis zu 5 Beispielen); er nutzt dieselbe Prüflogik wie das Sichten und speichert nichts. Die Startseite ist die Trefferliste: die Treffer des Jobsuchenden, neueste zuerst, 50 pro Seite, mit Titel, Firma, nächstem Ort samt Entfernung, Arbeitsmodell, Gehalt der Quelle (mit „hochgerechnet“), Treffer seit und einem Link pro Quelle; Filter nach Suchprofil, Bewerbungsstand (Standard „Neu“), Arbeitsmodell und „nicht mehr ausgeschriebene einblenden“ (sonst fehlen nicht mehr ausgeschriebene Treffer bei „Neu“ und „Interessant“); Hinweise „nicht mehr ausgeschrieben“ und „erfüllt Suchprofile nicht mehr“; Schnellaktionen „Interessant“ und „Verwerfen“ (optionaler Verwerfgrund), jeder Wechsel kommt in den Verlauf. Jeder Treffer hat eine Detailansicht (Link am Titel in der Trefferliste) mit Titel, Firma, Beschreibung, allen Orten samt Entfernung, allen Anzeigen mit Quelle, Veröffentlichung und Link, Gehalt, Arbeitsmodell und den bestandenen Suchprofilen bzw. „erfüllt Suchprofile nicht mehr“; dort ist der Bewerbungsstand frei zwischen allen sieben Ständen wählbar (Verwerfgrund optional bei „Verworfen“), der Verlauf listet jeden Wechsel mit von, nach und Zeitpunkt, und Notizen werden als ein Freitextfeld gespeichert. Die Seite Sichtungen (Link in der Navigation) listet die gescheiterten Sichtungen noch ausgeschriebener Stellen, neueste Stellen zuerst, 50 pro Seite, mit Titel, Firma, nächstem Ort samt Entfernung, Gehalt, einem Link pro Quelle und den Filtergründen pro Suchprofil; Filter nach dem Suchprofil, an dem die Stelle gescheitert ist. „Trotzdem aufnehmen“ macht eine Sichtung dauerhaft zum Treffer bei „Neu“ (mit Verlaufseintrag, Etikett „manuell aufgenommen“ in der Trefferliste); ein neues Sichten ändert daran nichts. Für den Betrieb gibt es ein Produktions-Image (Stufe `prod` im `Dockerfile`: Code, `vendor` ohne Dev-Pakete, kompilierte Assets, `APP_ENV=prod`) und `compose.prod.yaml` mit Caddy (HTTPS per Let's Encrypt für `JOBFINDER_DOMAIN`, einziger Dienst mit Ports), `app`, `worker`, `scheduler` und `db`, Secrets aus `.env.local` und rotierten Docker-Logs; die CI baut das Image bei jedem PR und Push, startet es mit Caddy (interne CA) und prüft Anmeldeseite, Worker und Scheduler, und auf `main` legt sie es mit grüner CI als `ghcr.io/sproxs/jobfinder:sha-<kurzer SHA>` und `:main` ab.

## Meilensteine

| Meilenstein | Status |
|---|---|
| Konzept Phase 1 | fertig |
| M1 – Fundament | fertig |
| M2 – Erste Quelle | fertig |
| M3 – Sichten & Liste | fertig |
| M3b – Betrieb | in Arbeit |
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
- 24.11.2026: #7 BA-Testdaten gesichert (`app:ba:probe`, `tests/Fixtures/ba/`), BA in `docs/quellen.md` live geprüft (PR #26)
- 25.11.2026: #8 Messenger, Scheduler und Statusseite (PR #28)
- 25.11.2026: #9 Stelle, Anzeige, Ort und Normalisierung (Fingerprint) (PR #29)
- 25.11.2026: #24 Twig auf 3.31.1 aktualisiert, `composer audit` ohne Hinweise (PR #30)
- 25.11.2026: #10 Zuordnen: Anzeige → Stelle, verschwundene Anzeigen (PR #31)
- 25.11.2026: #11 Gehalt aus BA-Vergütung lesen (PR #32)
- 25.11.2026: #12 BA-Abfragen aus Suchprofilen und Suche (PR #33)
- 25.11.2026: #13 BA-Details holen und normalisieren (PR #35)
- 25.11.2026: #16 Wöchentliches Datenbank-Backup (PR #34)
- 27.11.2026: #14 Regulärer BA-Lauf im Scheduler, `app:ba:lauf` (PR #36)
- 27.11.2026: #15 Wöchentlicher BA-Voll-Abgleich, `app:ba:voll-abgleich` (PR #37)
- 27.11.2026: #27 BA-Voll-Abgleich teilt Abfragen über 10.000 Treffer nach Facetten auf, `app:ba:probe-aufteilung` (PR #38)
- 28.11.2026: Entscheidungen für M3 (ADR 0003, Konzept § 2, § 3, § 4.2, § 4.3, § 4.5, § 4.7, § 5, § 6, § 7, § 8, Glossar), Tickets für M3 als GitHub Issues #39–#48 (PR #49)
- 28.11.2026: #39 Suchprofil ohne eigenen Ort: Umkreis um den Wohnort, „vor Ort okay“ entfällt (PR #51)
- 28.11.2026: #40 Sichtung mit Keywords und Ausschluss-Keywords, Bewerbungsstand und Verlauf, `app:sichten` (PR #52)
- 28.11.2026: #41 Sichtung prüft Ortskriterium nach Remote-Modus und speichert die Entfernung (PR #53)
- 28.11.2026: Nachtrag zu den M3-Entscheidungen: „Homeoffice möglich“ bei „nur remote“ in Konzept § 2, kein Umkreis bei „nur remote“ im Glossar (PR #50)
- 28.11.2026: #42 Sichtung prüft Mindestgehalt, Vermittlerstellen (Kennzeichen und Textmuster), ausgeschlossene Firmen und Branchen (PR #54)
- 28.11.2026: #44 Neues Sichten bei Änderungen an Suchprofil und Wohnort (PR #56)
- 28.11.2026: #48 Testlauf für Suchprofile (PR #57)
- 29.11.2026: #43 Sichten nach dem Zuordnen: angelegte oder geänderte Stellen werden für alle Jobsuchenden mit aktivem Suchprofil gesichtet (PR #55)
- 29.11.2026: #45 Trefferliste als Startseite mit Filtern und den Schnellaktionen „Interessant“ und „Verwerfen“ (PR #58)
- 01.12.2026: #46 Detailansicht mit Bewerbungsstand, Verlauf und Notizen (PR #59)
- 02.12.2026: #47 Sichtungen-Ansicht mit Filtergründen und „trotzdem aufnehmen“ (PR #60)
- 05.12.2026: Entscheidungen des PO zu Hosting, Backups und Mails im Konzept nachgezogen (§ 2, § 3, § 4.3, § 4.9, § 7, § 8)
- 07.12.2026: #62 Entscheidungen zum Betrieb (ADR 0004, Konzept § 2, § 3, § 4.1, § 4.9, § 4.10, § 6, § 7, § 8), neuer Meilenstein „M3b – Betrieb“ vor M4, Tickets #63–#69 und `po`-Tickets #70–#74 als GitHub Issues (PR #75)
- 07.12.2026: #63 Produktions-Image, `compose.prod.yaml` mit Caddy, CI baut und prüft das Image und legt es auf `main` in der GitHub Container Registry ab (PR #76)
- 07.12.2026: #64 Setup-Token für die erste Registrierung (PR #77)
- 07.12.2026: #66 Heartbeat pingt healthchecks.io (PR #78)
- 07.12.2026: #67 Kopfnavigation auf schmalen Bildschirmen: bei 390 px ist jede Seite ohne seitliches Scrollen bedienbar (PR #79)
- 08.12.2026: #65 Verschlüsseltes Backup nach Google Drive mit rclone crypt, `app:backup:aus-drive`, Wizard `bin/wizard-drive.sh` (PR #80)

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
- ~~Ort ist Pflicht, außer bei „nur remote“; Ort wird geocodiert~~ (seit #39 überholt: Suchprofile haben keinen Ort mehr, siehe unten)
- Listen (Keywords, Ausschluss-Keywords, ausgeschlossene Firmen und Branchen): ein Eintrag pro Zeile; Ränder abgeschnitten, Leerraum zusammengefasst, Leerzeilen und Dubletten (ohne Groß/klein, der erste bleibt) entfernt (`Listeneingabe`). Kommas gehören zum Eintrag. Gespeichert als JSON-Spalten, je Eintrag höchstens 255 Zeichen.
- Neue Suchprofile sind aktiv, Remote-Modus „egal“, „Vermittlerstellen ausschließen“ aus. `remote_modus` als PHP-Enum `RemoteModus` (VARCHAR(20)); Mindestgehalt als ganze Euro (`INT`, leer = keins), Umkreis als ganze km.
- Löschen ist endgültig, mit Rückfrage im Browser (`data-turbo-confirm`). (De)aktivieren setzt `geaendert_am` wie jede andere Änderung.
- Routen: `/suchprofile` (Liste, nach Name sortiert), `/suchprofile/neu`, `/suchprofile/{id}/bearbeiten`, `POST /suchprofile/{id}/umschalten`, `POST /suchprofile/{id}/loeschen` (beide mit CSRF, ungültiges Token → 403). Fremde Suchprofile ergeben 404. Link „Suchprofile“ in der Navigation.
- Formulardaten laufen über `SuchprofilAngaben` (Validierungsregeln), gespeichert über den Service `SuchprofilBearbeitung`

Kleine Entscheidungen aus PR #26 (#7):
- Zugriff auf die BA über das Interface `BaJobsuche` (`suche(parameter, version)`, `details(referenznummer)`), Implementierung `HttpBaJobsuche`. Sie liefert die Antwort roh zurück, auch bei 4xx/5xx; nur Netzwerkfehler werfen. 1 Sekunde Abstand zwischen Anfragen (pro Prozess, eigene Drossel, nicht die von Nominatim), Timeout 20 s. Der API-Key steht als Konstante im Code, weil er öffentlich bekannt ist.
- `app:ba:probe [--ziel=…]` ruft eine feste Auswahl ab (Service `BaProbe`): 8 Suchen (darunter v4 und eine ungültige `size`), Details für die ersten 6 verschiedenen Referenznummern aus den Suchen, eine unbekannte Anzeige und 5 große Suchen (`size=100`) für `verguetung.json`. Er endet mit Fehler, wenn weniger als 5 Details oder 20 Vergütungsangaben zusammenkommen.
- Fixtures: JSON-Antworten werden dekodiert, anonymisiert und neu formatiert abgelegt (eingerückt, Umlaute und `/` unmaskiert, `50000.0` bleibt Kommazahl, `{}` bleibt Objekt). Nicht-JSON-Antworten liegen roh als `.txt`. `abrufe.json` listet jede Datei mit Pfad, Status und Content-Type; ein neuer Lauf löscht nur die dort gelisteten Dateien.
- `verguetung.json` zählt die verschiedenen Kombinationen der strukturierten Felder (`verguetungsangabe`, `artDerVerguetung`, `gehaltsspanneVon/Bis`, `festgehalt`), weil es das Freitextfeld `verguetung` aus dem Ticket nicht mehr gibt.
- Service `Testdaten\Anonymisierung` (für alle künftigen Fixtures aus echten Antworten und Mails): ersetzt Mailadressen durch `kontakt@example.org`, Telefonnummern (ab 7 Ziffern mit Vorwahl, auch über Zeilenumbrüche) durch `+49 000 0000000` und Namen nach „Frau/Herr“, „Ansprechpartner(in)/Ansprechperson/Kontaktperson“, in Bildnachweisen („Bild …: @ <Name>“, „Foto: <Name>“, „© <Name>“) und in „ich bin <Vorname>“ durch „Erika Muster“; ein so erkannter Name wird im ganzen Text ersetzt. Dazu kommt eine feste Liste häufiger deutscher Vornamen: Vorname + großgeschriebener Nachname wird überall ersetzt, auch in Firmennamen, ein Vorname allein nicht. Ersetzt werden Werte und Objektschlüssel (die BA-Facetten zählen Arbeitgeber unter ihrem Namen). Firmennamen ohne Personennamen und Firmenadressen bleiben.
- `BaFixturesTest` prüft die abgelegten Dateien: Jede ist ein Fixpunkt der Anonymisierung, alle geforderten Abrufe sind da, mindestens 20 Vergütungsangaben.

Vom PO entschieden (PR #26, #7), im Konzept § 4.3, § 4.5, § 5 und in `docs/quellen.md` nachgezogen:
- BA-Details werden weiter für jede neue Anzeige geholt (Beschreibung, Vermittler-Flags), obwohl Titel, Firma, Orte, Vergütung und Homeoffice schon in der Suche stehen.
- Gehalt aus den strukturierten Feldern statt Regex auf `verguetung`. Bei einer Spanne zählt gegen das Mindestgehalt der obere Wert. Stundenlöhne werden mit × 40 h × 52 Wochen hochgerechnet und gekennzeichnet (`Stelle.gehalt_hochgerechnet`).
- Kein Homeoffice-Filter in der Abfrage (`arbeitszeit=ho` liefert nichts); `homeofficemoeglich: true` setzt „Homeoffice möglich“, sonst unbekannt. `nur remote` fragt deutschlandweit ab, mit Seitenlimit. `Anzeige.aus_homeoffice_abfrage` entfällt.
- Branche ist bei BA-Anzeigen unbekannt und schließt nicht aus.
- Die Vermittler-Flags der Details machen eine Anzeige zusätzlich zur Abfrage zur Vermittlerstelle (`Stelle.ist_vermittlerstelle`).
- Abfragen mit mehr als 10.000 Treffern werden für den Voll-Abgleich aufgeteilt (#27).
- Firmennamen, die einen Personennamen enthalten (Einzelunternehmen wie „… Consult Vorname Nachname“), werden in Fixtures anonymisiert wie andere Namen (in `CLAUDE.md` nachgezogen).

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

Kleine Entscheidungen aus PR #29 (#9):
- `Stelle` speichert zusätzlich `firma_normalisiert` und `titel_normalisiert` (das Ticket verlangt die normalisierten Werte; Konzept § 5 nachgezogen). Fingerprint = SHA-256 (hex, 64 Zeichen) aus normalisierter Firma und normalisiertem Titel, mit Zeilenumbruch getrennt. Index auf `fingerprint`, nicht eindeutig, weil eine getrennte Anzeige eine eigene Stelle mit demselben Fingerprint bekommt.
- Normalisierung in `App\Service\Zuordnung\Normalisierung` (ohne Abhängigkeiten). Die Stelle setzt normalisierte Werte und Fingerprint selbst, im Konstruktor und in `firmaUndTitelSetzen()`, also immer vor dem Speichern; keine Doctrine-Listener.
- Firma: klein, Leerraum (auch geschützte Leerzeichen) vereinheitlicht, Satzzeichen weg. Lange Rechtsformen fallen überall im Namen weg (`GmbH`, `gGmbH`, `mbH`, `UG (haftungsbeschränkt)`, `e. V.`, `… & Co. KG/KGaA/OHG` und abgekürzt `… & Co.`), etwa „zeitconcept GmbH Landshut“ → „zeitconcept landshut“. Kurze (`AG`, `SE`, `KG`, `KGaA`, `OHG`, `GbR`, `eG`, `UG`, `Ltd`, `Inc`, `LLC`, `plc`, `B.V.` …) nur am Ende, damit z. B. „SE Consulting“ heil bleibt; besteht der Name nur aus einer Rechtsform, bleibt sie stehen.
- Titel: klein, Leerraum vereinheitlicht; Gendersuffixe `*in`, `:in`, `_in`, `/in`, `/-in` (auch `-innen`) weg; Klammerzusätze in runden und eckigen Klammern weg, auch eine von der Quelle abgeschnittene offene Klammer am Ende („… (junge...“); „m/w/d“ und Varianten (`m|w|d`, `f`, `x`, `i`, `div`) und „all genders“ auch ohne Klammern; „...“ und „…“ weg; Gedankenstriche werden zu Bindestrichen. Satzzeichen innerhalb eines Wortes bleiben („C++“, „.NET“, „Node.js“, „Full-Stack“), Satzzeichen am Wortrand und Wörter nur aus Satzzeichen fallen weg.
- `Stelle.firma` und `titel` (und die normalisierten Werte) sind `TEXT`, damit lange Titel einer Quelle nicht am Speichern scheitern.
- `Stelle.ist_vermittlerstelle` ist nullable (null = unbekannt). `Stelle.arbeitsmodell` ist das Enum `Arbeitsmodell` (`remote`, `hybrid`, `homeoffice_moeglich`, `vor_ort`, `unbekannt`), Standard `unbekannt`. Gehalt als `gehalt_min`/`gehalt_max` (Festgehalt: beide gleich), Minimum über Maximum wird abgelehnt; `gehalt_hochgerechnet` ist ohne Betrag immer falsch.
- `Anzeige.quelle` ist wie `QuellenLauf.quelle` ein String (höchstens 50 Zeichen), `externe_id` höchstens 255 Zeichen, `url` und `veroeffentlicht_am` nullable (manuell erfasste Anzeigen). `StellenOrt.plz`, `lat` und `lon` sind nullable; Orte werden mit der Stelle gelöscht (`ON DELETE CASCADE`), Anzeigen nicht.

Kleine Entscheidungen aus PR #30 (#24):
- Nur die Lock-Datei ist geändert (`twig/twig` v3.30.0 → v3.31.1). Die Versionsangabe `"twig/twig": "^2.12|^3.0"` in `composer.json` bleibt, obwohl `config.bump-after-update` sie beim Update auf `^2.12|^3.31.1` angehoben hätte; das Ticket verlangt nur ein Update der Lock-Datei.
- Composer 2.11 ergänzt in `composer.lock` bei den mitaktualisierten Twig-Abhängigkeiten `symfony/deprecation-contracts` und `symfony/polyfill-mbstring` das Feld `published-time`; ihre Versionen bleiben gleich.

Kleine Entscheidungen aus PR #31 (#10):
- Gemeinsames Schema der Quellen: `App\Service\Zuordnung\NormalisierteAnzeige` (Quelle, externe ID, Firma und Titel roh, Orte als `NormalisierterOrt`, URL, Rohdaten, Veröffentlichung, Beschreibung, Branche, Arbeitsmodell, Gehalt, Vermittlerstelle). Service `Zuordnung::zuordnen()` liefert die Anzeige und die gegriffene Regel (`ZuordnungsArt`: Anzeige aktualisiert, Stelle zugeordnet, neue Stelle) für die Zähler im Quellenlauf.
- Die Zuordnung speichert nach jeder Anzeige (`flush`), damit eine zweite Anzeige derselben Stelle im selben Lauf die Stelle schon findet. Zeitpunkt aus der Uhr (`ClockInterface`), nicht aus der Anzeige.
- 90 Tage: Die Stelle passt, wenn `zuletzt_gesehen` ≥ jetzt − 90 Tage. Passen mehrere Stellen, gewinnt die zuletzt gesehene (bei Gleichstand die neueste).
- Bestehende Anzeige (gleiche Quelle + externe ID): URL und Veröffentlichung werden übernommen, wenn die Quelle sie liefert; Rohdaten werden auf oberster Ebene ersetzt (`array_replace`), damit z. B. BA-Details erhalten bleiben, wenn nur das Suchergebnis neu kommt. `abgerufen_am` bleibt der erste Abruf.
- Service `VerschwundeneAnzeigen::markieren()` bekommt Anzeige-Entitäten; welche verschwunden sind, entscheidet der Aufrufer (#15).

Kleine Entscheidungen aus PR #32 (#11):
- Service `App\Service\Ba\BaGehalt::lesen(array $anzeige): ?Gehalt`, ohne Abhängigkeiten; bekommt die Anzeige aus Suche oder Details und liest nur die Vergütungsfelder. Ergebnis ist das Wertobjekt `App\Service\Gehalt\Gehalt` (`min`, `max`, `hochgerechnet`, `wertFuerMindestgehalt()` = `max`) oder null für unbekannt. `Gehalt` lehnt Beträge ≤ 0 und min > max ab.
- Beträge werden nach dem Hochrechnen kaufmännisch auf ganze Euro gerundet (15,33 €/h × 2080 = 31.886,40 → 31.886 €), weil `gehalt_min`/`gehalt_max` ganze Euro sind.
- Unbekannt sind außerdem: fehlende oder unbekannte `artDerVerguetung`, eine Spanne mit nur einem Wert, Beträge im falschen Feld (z. B. `festgehalt` bei `GEHALTSSPANNE`), Beträge als Text oder Wahrheitswert, Beträge, die auf 0 runden, eine verkehrte Spanne (von > bis) und Werte über 2.147.483.647 € (passen nicht in die INT-Spalte). Werte werden exakt verglichen (`JAHRESGEHALT`, nicht `jahresgehalt`).
- Der Test liest alle 92 Kombinationen aus `verguetung.json` als eigene Testfälle und prüft zusätzlich, dass die Fixture genau die fünf bekannten Kombinationen enthält; kommt eine neue hinzu, schlägt er an.

Kleine Entscheidungen aus PR #33 (#12):
- Wertobjekt `App\Service\Ba\BaAbfrage` (`was`, `wo`, `umkreisKm`, `vermittlerAusschliessen`) mit `parameter(?veroeffentlichtseit)` (Reihenfolge `was`, `wo`, `umkreis`, `angebotsart=1`, `zeitarbeit`/`pav`, `veroeffentlichtseit`; ohne `page`/`size`), `schluessel()` zum Zusammenlegen und `bezeichnung()` für `QuellenLauf.abfrage` (z. B. „„PHP“ in München (25 km), ohne Vermittler“). Ort und Umkreis gibt es nur zusammen, der Umkreis ist > 0, `veroeffentlichtseit` ≥ 1.
- `BaAbfragen::ausSuchprofilen()` ist ohne Abhängigkeiten; `fuerAktiveSuchprofile()` lädt die aktiven Suchprofile aller Jobsuchenden über `SuchprofilRepository::aktive()` (nach ID). Die Reihenfolge folgt Suchprofilen und Keywords.
- `wo` ist der Ort als Label, nicht die Koordinaten; die BA löst ihn selbst auf. (Seit #39 der Wohnort statt des Orts im Suchprofil.)
- Zusammengelegt wird ohne Rücksicht auf Groß/Kleinschreibung von Keyword und Ort; Umkreis und Vermittlerausschluss müssen gleich sein (kein Zusammenlegen auf den größeren Umkreis). Die erste Schreibweise bleibt.
- Ein Suchprofil ohne Umkreis, das nicht „nur remote“ ist (über das Formular nicht möglich), ergibt keine Abfrage statt einer deutschlandweiten. (Seit #39: Umkreis statt Ort oder Umkreis.)
- `BaSuche::suchen(abfrage, ?veroeffentlichtseit, ?seitenlimit)` liefert ein `BaSuchergebnis` (rohe Einträge aus `ergebnisliste`, `maxErgebnisse`, gelesene Seiten, vollständig ja/nein, Fehler, `unvollstaendigWeil()`). Es blättert, bis eine Seite leer ist oder alle `maxErgebnisse` da sind (spart die leere letzte Seite). Eine leere Seite gilt als vollständig, auch wenn weniger als `maxErgebnisse` kamen, weil sich die Trefferzahl während des Blätterns ändern kann.
- Konfiguration in `.env`: `BA_SEITENGROESSE=100` (1–500), `BA_SEITENLIMIT=10` (pro Aufruf überschreibbar), `BA_ABSTAND_SEKUNDEN=1` (Drossel in `HttpBaJobsuche`, ≥ 0). Seiten mit `page × size` über 10.000 werden nicht abgefragt, das Ergebnis ist dann unvollständig.
- Unvollständig mit Fehlertext „Seite n: …“ sind: Netzwerkfehler und Timeouts (Transport-Ausnahmen des HTTP-Clients), jeder HTTP-Status außer 200 (bei JSON-Fehlern der BA mit Code und Parameter, z. B. „HTTP 400 (EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT: size)“), kein JSON und eine `ergebnisliste`, die keine Liste von Objekten ist. Seitenlimit und 10.000er-Grenze sind kein Fehler: unvollständig mit Grund, `fehler` bleibt leer. Die bis dahin gelesenen Anzeigen bleiben im Ergebnis.

Kleine Entscheidungen aus PR #35 (#13):
- `App\Service\Ba\BaNormalisierung::normalisieren(suche, ?details)` übersetzt eine BA-Anzeige in `NormalisierteAnzeige` (ohne Abhängigkeiten außer `BaGehalt`). Felder der Details haben Vorrang, fehlende kommen aus dem Eintrag der Suche. Ohne Referenznummer, Firma oder Titel wirft sie `UnbrauchbareBaAnzeige`. Texte bleiben unverändert, leere oder nur aus Leerraum bestehende gelten als fehlend.
- `BaDetails::holen(einträge)` bekommt die Einträge eines Suchergebnisses und liefert ein `BaDetailergebnis` (normalisierte Anzeigen in der Reihenfolge der Suche, Zähler `detailsGeholt`, `bekannt`, `uebersprungen` und je ein Grund pro übersprungener Anzeige, auch als Info im Log). Ob eine Anzeige bekannt ist, fragt `AnzeigeRepository::vorhandeneExterneIds(quelle, ids)` in einer Abfrage pro 1.000 IDs ab.
- Bekannte Anzeigen bekommen keinen Detail-Abruf, werden aber aus der Suche normalisiert und mitgeliefert (ohne Beschreibung, Vermittlerstelle unbekannt), damit #14 sie zuordnen und `zuletzt_gesehen` setzen kann.
- Rohdaten: `{"suche": …, "details": …}`, bei bekannten Anzeigen nur `{"suche": …}`. Weil die Zuordnung Rohdaten auf oberster Ebene ersetzt, bleiben die Details einer bekannten Anzeige erhalten.
- Orte: jede `stellenlokationen[]` mit `adresse.ort` als Label; ohne Ortsnamen fällt der Eintrag weg. PLZ nur als Text, Koordinaten nur, wenn `breite` und `laenge` beide Zahlen sind. Bei neuen Anzeigen kommen die Orte aus den Details, weil die Suche mit `wo` nur die Orte im Umkreis enthält.
- URL: `externeURL`, sonst `https://www.arbeitsagentur.de/jobsuche/jobdetail/<referenznummer>`.
- Veröffentlichung: `datumErsteVeroeffentlichung`, sonst `veroeffentlichungszeitraum.von`, als Datum um 0 Uhr; ein anderes Format als `YYYY-MM-DD` ergibt kein Datum.
- Vermittlerstelle: ja, sobald eines der beiden Flags `true` ist; nein nur, wenn beide `false` sind; in allen anderen Fällen (beide fehlen, eins `false` und das andere fehlt, Werte ohne Wahrheitswert) unbekannt. Ohne Details unbekannt. Arbeitsmodell: nur `homeofficemoeglich: true` (als Wahrheitswert) ergibt „Homeoffice möglich“.
- Übersprungen und gezählt wird bei jedem Fehler der Details: Netzwerkfehler und Timeout, jeder HTTP-Status außer 200 (mit Fehlercode der BA, z. B. „Details HTTP 404 (STELLENANGEBOT_NICHT_GEFUNDEN)“), kein JSON, JSON ohne Anzeige; ebenso Einträge ohne Referenznummer, Firma oder Titel. Kommt eine Referenznummer in einem Aufruf doppelt vor, zählt nur der erste Eintrag.
- Keine eigene Drossel: Details laufen über `HttpBaJobsuche` mit demselben Abstand wie die Suche (`BA_ABSTAND_SEKUNDEN`).

Kleine Entscheidungen aus PR #34 (#16):
- Ablauf: Der Scheduler schickt `BackupErstellen` an den Worker (wie den Heartbeat). Der Service `Backup\Sicherung` schreibt den Dump über das Interface `Datenbankdump` (Implementierung `PostgresDatenbankdump`: `pg_dump --format=custom --no-owner --no-privileges`, Zugangsdaten aus der Doctrine-Verbindung als `PGHOST`/`PGPORT`/`PGUSER`/`PGPASSWORD`, Timeout 1 h) und räumt danach über `BackupAblage` auf.
- Zeitplan über `BACKUP_ZEITPLAN` als englischer Wochentag plus Uhrzeit (`sunday 03:00`) in der Zeitzone von PHP (im Container Europe/Berlin), statt eines Cron-Ausdrucks: Der bräuchte die zusätzliche Abhängigkeit `dragonmantank/cron-expression`. Eigener Trigger `App\Scheduler\Wochentermin`, der in Ortszeit rechnet; Symfonys `every('1 week')` würde sich bei der Zeitumstellung um eine Stunde verschieben.
- Dateiname `jobfinder-JJJJ-MM-TT-HHMMSS.dump`; Verzeichnis über `BACKUP_VERZEICHNIS` (Standard `/backups`, in den Tests `var/test/backups`). Aufgeräumt werden nur Dateien nach diesem Muster, nach Namen sortiert; andere Dateien im Verzeichnis bleiben.
- Volume `backups` in `app`, `worker` und `scheduler` (über den gemeinsamen Block in `compose.yaml`). Das Image legt `/backups` für `www-data` an.
- `pg_dump`/`pg_restore` 18 kommen aus dem offiziellen PGDG-Apt-Repository (`postgresql-client-18`), weil Debian trixie nur Version 17 hat und pg_dump nicht älter als der Server sein darf.
- Ein `BackupLauf` wird erst nach dem Dump gespeichert (Erfolg oder Fehler), damit der Dump keinen halben Lauf enthält. Bricht der Prozess mitten im Dump ab, gibt es keinen Eintrag; die Statusseite warnt dann nach 8 Tagen. Nach einem Wiederherstellen fehlen deshalb auch das Protokoll des eingespielten Backups und aller späteren.
- `BackupLauf.groesse` in Bytes (`BIGINT`), nur bei Erfolg; `datei` ist der Dateiname ohne Verzeichnis. Ein Fehlschlag entfernt die halb geschriebene Datei und wirft nicht: Der Messenger wiederholt das Backup nicht sofort, der Fehler steht im Protokoll und auf der Statusseite. `app:backup` endet dann mit Fehlercode.
- Ältere Dumps löscht nur ein erfolgreiches Backup.
- Statusseite: Kachel „Backup“ mit Zeitpunkt, Datei und Größe des letzten Backups und dem nächsten Termin. Fehlgeschlagen: rote Meldung mit Fehlertext und Zeitpunkt des letzten erfolgreichen Backups. Älter als 8 Tage (gemessen am Ende des Laufs): rote Meldung. Ohne jedes Backup: „Noch kein Backup“ ohne Warnung, weil vor dem ersten Termin nichts versäumt ist. Twig-Filter `dateigroesse` (Basis 1024, „3,0 MB“).
- `app:backup:wiederherstellen [datei] [--force]`: ohne Datei listet er die Backups; Datei als Name im Backup-Verzeichnis oder als Pfad. Rückfrage vor dem Einspielen, ohne Interaktion nur mit `--force`. `pg_restore --clean --if-exists --single-transaction --exit-on-error`: scheitert es, bleibt die Datenbank unverändert. Worker und Scheduler stoppt man vorher von Hand (README).
- Der Docker-Smoke-Test der CI sichert, ändert, stellt wieder her und prüft den Wert (neuer Schritt „Backup und Wiederherstellen“), dazu die Version von pg_dump im Worker und den Eintrag im Zeitplan.

Kleine Entscheidungen aus PR #36 (#14):
- `veroeffentlichtseit` zählt Kalendertage in der Zeitzone von PHP (im Container Europe/Berlin): Lauf gestern 23:30, jetzt 00:15 → 2. Ein Zeitpunkt in der Zukunft zählt wie heute (1).
- Drei Messages auf `async`: `BaLaufStarten` (Scheduler, `app:ba:lauf`) baut die Abfragen und legt pro Abfrage einen offenen `QuellenLauf` an → `BaAbfrageSuchen` (eine pro Abfrage) blättert → `BaAnzeigenZuordnen` holt Details, normalisiert, ordnet zu und schließt den Lauf ab. Die Logik steckt im Service `BaLauf`, die Handler reichen nur weiter.
- Die Einträge der Suche reisen in `BaAnzeigenZuordnen` mit (bei 10 Seiten à 100 etwa 1–2 MB in `messenger_messages`), damit eine Wiederholung der Zuordnung die Suche nicht wiederholt.
- Wird ein schon abgeschlossener Lauf erneut zugestellt, passiert nichts.
- Scheitert ein Schritt endgültig (nach 3 Wiederholungen), schließt der Listener `QuellenLaufAbbrechen` (auf `WorkerMessageFailedEvent`) den Lauf mit „Abgebrochen: <Fehler>“ ab; ein durch einen Datenbankfehler geschlossener EntityManager wird vorher zurückgesetzt.
- Zähler: `abgerufen` = Einträge der Suche (vor dem Entfernen doppelter Referenznummern), `neu` = neu angelegte Anzeigen, `aktualisiert` = bekannte Anzeigen.
- `app:ba:lauf` gibt den Lauf an den Worker; `app:ba:lauf --sofort` ruft dieselben Schritte direkt auf, fängt Fehler pro Abfrage ab, zeigt eine Tabelle pro Abfrage und „Stellen insgesamt: n“ und endet mit Fehlercode, wenn eine Abfrage einen Fehler hatte.
- Konfiguration in `.env`: `BA_LAUF_INTERVALL="4 hours"` (Angabe für `DateInterval`), `BA_VEROEFFENTLICHTSEIT_START=14` (≥ 1). Der erste Lauf nach dem Start des Schedulers kommt erst nach einem Intervall.
- Test-Helfer `App\Tests\BaFixturesAttrappe` beantwortet Suche und Details aus `tests/Fixtures/ba/`. Der Pipeline-Test startet den Kernel vor jedem Lauf neu, weil der Postgres-Transport nach leerer Queue bis zu 60 s nur per LISTEN/NOTIFY nachfragt.

Kleine Entscheidungen aus PR #37 (#15):
- Regel „Anzeige gehört zu Abfrage“: Jeder BA-Lauf (regulär und Voll-Abgleich) merkt sich nach dem Zuordnen für jede zugeordnete Anzeige den `abfrage_schluessel` seines Laufs in der neuen Tabelle `abfrage_anzeige` (eine Zeile pro Abfrage und Anzeige, mit erstem und letztem Fund; Upsert per SQL in `AbfrageAnzeigeRepository::merken()`, gelöscht mit der Anzeige). Eine Anzeige kann zu mehreren Abfragen gehören, deshalb eine eigene Tabelle statt eines Felds an der Anzeige. Abfragen aus gelöschten oder geänderten Suchprofilen laufen nicht mehr, ihre Anzeigen werden also nie gegen sie abgeglichen.
- Verschwunden ist eine Anzeige nach dem Voll-Abgleich einer Abfrage, wenn er vollständig war (kein Seitenlimit, keine 10.000er-Grenze, kein Fehler), die Anzeige aktiv ist und zu der Abfrage gehört, die Suche ihre Referenznummer nicht geliefert hat (auch nicht als unbrauchbaren Eintrag) und ihr `zuletzt_gesehen` vor dem Start des Voll-Abgleichs liegt. Die letzte Bedingung schützt Anzeigen, die eine andere Abfrage oder ein regulärer Lauf währenddessen gesehen hat. Sieht eine andere Abfrage desselben Abgleichs sie erst danach, wird sie über die Zuordnung wieder aktiv.
- Alle Abfragen eines Voll-Abgleichs bekommen denselben Startzeitpunkt (`QuellenLauf.gestartet`), daran misst sich „seit dem Start gesehen“.
- `BaLaufStarten` trägt die Art (`regulaer` Standard, `voll_abgleich`); dieselben Messages, Handler und Schritte in `BaLauf` wie im regulären Lauf. `BaAbfrageSuchen.veroeffentlichtseit` ist im Voll-Abgleich null.
- Eigenes Seitenlimit `BA_VOLL_ABGLEICH_SEITENLIMIT=100` (100 × 100 = 10.000er-Grenze), damit Abfragen bis 10.000 Treffer vollständig werden können.
- Zeitplan `BA_VOLL_ABGLEICH_ZEITPLAN="saturday 03:00"` (Wochentermin wie beim Backup). „Nicht zeitgleich mit dem Backup“ heißt: mindestens 60 Minuten Abstand innerhalb der Woche (`Wochentermin::abstandInMinuten()`), sonst wirft `Schedule` beim Start des Schedulers.
- `QuellenLauf.verschwunden` (INT, Standard 0) zählt die verschwundenen Anzeigen.
- `app:ba:voll-abgleich` wie `app:ba:lauf` (gemeinsame Basisklasse `BaLaufAusfuehren`); mit `--sofort` zeigt die Tabelle zusätzlich „Verschwunden“, die Zeile pro Abfrage heißt „(ohne Datumsgrenze)“.

Kleine Entscheidungen aus PR #38 (#27):
- Facetten und Reihenfolge fest im Code: `BaAufteilung::FACETTEN = ['befristung', 'berufsfeld']`, beide live geprüft (`docs/quellen.md` „Facetten zum Aufteilen“). Zerlegt wird nach der ersten noch nicht benutzten Facette, die auf der ersten Seite der (Teil-)Abfrage mindestens zwei Werte mit Treffern hat; Werte mit 0 fallen weg. Eine benutzte Facette fällt aus der Liste, weil die BA sie in der Teilabfrage ohne den eigenen Filter zählt.
- Ob aufgeteilt wird, entscheidet die erste Seite: `BaSuche::suchen(…, seitenlimit: 1)`, dann `BaSuche::fortsetzen()` ab Seite 2, damit eine Abfrage bis 10.000 Treffer keine Anfrage mehr kostet als bisher. Die Anzeigen der ersten Seite einer zerlegten Abfrage werden verworfen, die Teilabfragen liefern sie.
- Lässt sich eine zu große (Teil-)Abfrage nicht weiter zerlegen, wird sie wie bisher bis zur 10.000er-Grenze gelesen (damit die Anzeigen gesehen werden), bleibt aber unvollständig; dazu eine Warnung im Log.
- „Summe erreicht“ heißt: Summe der `maxErgebnisse` der Teilabfragen ≥ `maxErgebnisse` der zerlegten Abfrage, geprüft auf jeder Ebene. Fehler und Gründe einer Teilabfrage stehen mit Filter im Ergebnis, z. B. „Teilabfrage befristung=2: Seite 1: HTTP 500“. Anzeigen, die zwei Teilabfragen liefern, kommen nur einmal (nach Referenznummer).
- `QuellenLauf.teilabfragen` (INT, Standard 0) zählt alle abgefragten Teilabfragen, auch zerlegte (z. B. 2 nach `befristung`, eine davon in 2 nach `berufsfeld` → 4); 0 = nicht aufgeteilt. Der reguläre Lauf teilt nie auf. Spalte „Teilabfragen“ in `app:ba:voll-abgleich --sofort`.
- `BaSuchergebnis` trägt zusätzlich `filter`, `facetten` (Zählungen der ersten Seite, Werte immer als Text) und `teilabfragen`; Facetten liest `BaFacetten::lesen()`.
- Live-Prüfung als eigener Befehl `app:ba:probe-aufteilung [--was=Mitarbeiter] [--ziel=…]` (Service `BaAufteilungProbe`) statt als Teil von `app:ba:probe`, damit die bestehenden Fixtures beim Prüfen nicht neu entstehen. Ablage unter `tests/Fixtures/ba/aufteilung/`, jede Antwort mit `size=1`, Bericht `aufteilung.json`. Das Ablegen der Antworten (`BaAntwortAblage`) teilen sich beide Proben.
- In den Antworten der Aufteilungsprobe sind alle Schlüssel der Facette `arbeitgeber` durch „Arbeitgeber 1“ … „Arbeitgeber 5840“ ersetzt (über alle Dateien einheitlich nummeriert, Zählungen unverändert), weil die Facette tausende Firmen mit Inhabernamen zählt, die die Anonymisierung nicht erkennt. Personennamen in `firma` sind von Hand ersetzt. `BaFixturesTest` prüft die Platzhalter, der README beschreibt den Schritt nach einer neuen Probe.
- Der Test gegen die echten Antworten (`BaAufteilungTest::testZerlegtDieEchteAbfrageVollstaendig`) beantwortet Teilabfragen ohne eigene Fixture (`befristung=<b>&berufsfeld=<f>`) mit der Zählung der Facette `berufsfeld` in `teil-befristung-<b>.json`; die eine live abgefragte Kombination liefert `kombiniert.json`.

Kleine Entscheidungen aus PR #51 (#39):
- „Wohnort gefunden“ heißt: Label und Koordinaten vorhanden (`Jobsuchender::istWohnortBekannt()`). Ein eingetragener, aber nicht gefundener Wohnort zählt wie keiner: Abfragen deutschlandweit, Hinweis auf der Seite Suchprofile.
- `wo` ist das Label des Wohnorts, wie im Kandidatenprofil eingegeben (wie bisher beim Ort des Suchprofils).
- „nur remote“ speichert keinen Umkreis, auch wenn einer eingegeben ist; ein ungültiger Umkreis (leer, 0, negativ) wird bei „nur remote“ nicht bemängelt. Fehlermeldung bei den anderen Modi: „Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.“
- Migration `Version20261128040000`: „vor Ort okay“ → „egal“, Umkreis bei „nur remote“ auf NULL, `ort_label`/`ort_lat`/`ort_lon` entfernt. `down()` legt nur die Spalten wieder an (leer).
- Der Migrationstest spielt die Migration in einem eigenen Schema innerhalb einer Transaktion ab, die zurückgerollt wird. Dafür ist der Namespace `DoctrineMigrations` in `autoload-dev` eingetragen.
- `SuchprofilBearbeitung` braucht keinen Geocoder mehr; `SuchprofilGespeichert` entfällt, die Methoden liefern das Suchprofil.
- Das Formular zeigt jetzt auch Fehler, die keinem Feld gehören (`form_errors`), z. B. ein ungültiges CSRF-Token oder unbekannte Felder.
- Liste: Zeile „Umkreis“ statt „Ort“: „30 km um <Wohnort>“, ohne gefundenen Wohnort „30 km um den Wohnort“, bei „nur remote“ „–“.
- `SuchprofilRepository::aktive()` lädt die Jobsuchenden mit (ein JOIN statt einer Abfrage pro Jobsuchendem).

Kleine Entscheidungen aus PR #52 (#40):
- Keyword-Regel in `App\Service\Sichtung\Keywordregel`: Vergleich nach Case-Folding (`mb_convert_case(…, MB_CASE_FOLD)`, so trifft „Straßenbau“ auch „STRASSENBAU“); Leerraum (auch geschützte Leerzeichen und Zeilenumbrüche) zählt als ein Leerzeichen, ein Bindestrich nicht („Software Engineer“ trifft „Software-Engineer“ nicht). Titel und Beschreibung werden getrennt geprüft, eine Phrase trifft nicht über die Grenze. Sonderzeichen gelten wörtlich („C++“, „.NET“).
- Filtergründe als Text: „Kein Keyword in Titel oder Beschreibung“, „Ausschluss-Keyword „X“ im Titel“ (eine Zeile pro treffendem Ausschluss-Keyword); alle Gründe eines Suchprofils werden gesammelt. `filtergruende` (JSON) ist eine Liste `{suchprofil_id, suchprofil, gruende}` mit dem Namen zum Zeitpunkt des Sichtens, `bestandene_suchprofile` (JSON) eine Liste von IDs.
- Jeder Jobsuchende bekommt Sichtungen, auch ohne aktives Suchprofil (dann ohne Treffer und ohne Filtergründe), wie im Glossar („jede bekannte Stelle hat pro Jobsuchendem genau eine Sichtung“). So fallen Treffer bei „Neu“ auch zurück, wenn das letzte Suchprofil deaktiviert wird.
- `treffer_seit` ist der Zeitpunkt, seit dem die Sichtung (zuletzt) Treffer ist: Ein zurückgefallener Treffer verliert ihn, wird er wieder Treffer, bekommt er einen neuen. Stand und Verlauf bleiben; weil nur Treffer bei „Neu“ zurückfallen, entsteht beim Wiedereintritt kein neuer Verlaufseintrag (der Stand war ja die ganze Zeit „Neu“).
- „Erfüllt Suchprofile nicht mehr“ ist kein eigenes Feld: `Sichtung::erfuelltSuchprofile()` = mindestens ein bestandenes Suchprofil beim letzten Sichten; bei einem Treffer ohne bestandenes Suchprofil zeigt die UI den Hinweis.
- Bewerbungsstand als Enum `Bewerbungsstand` (VARCHAR(20)), null, solange die Sichtung nie Treffer war. `Sichtung::standWechseln()` (nur für Treffer, gleicher Stand = kein Eintrag) und `manuellAufnehmen()` gibt es schon für die Tests; benutzt werden sie ab #46 und #47.
- Die Tabelle `sichtung` hat nur die Spalten, die dieses Ticket braucht; `entfernung_km` (#41), `verwerfgrund` und `notizen` (#46) und `gemeldet_am` (M6) kommen mit ihren Tickets.
- `Sichten::alleSichten()` arbeitet in Portionen zu 100 Stellen und leert danach den EntityManager. `app:sichten` läuft direkt im Befehl, nicht über den Worker; ohne Jobsuchende warnt er, eine unbekannte E-Mail ist ein Fehler.

Kleine Entscheidungen aus PR #53 (#41):
- Entfernung nach der Haversine-Formel (Kugel, mittlerer Erdradius 6371 km), kaufmännisch auf ganze km gerundet und als `sichtung.entfernung_km` (INT, nullable) gespeichert. Verglichen wird der gerundete Wert mit dem Umkreis; die Grenze gehört zum Umkreis (30 km bei Umkreis 30 km ist drin, 30,4 km zählt als 30).
- Die Entfernung gehört zur Sichtung, nicht zum Suchprofil: Sie wird bei jedem Sichten neu gemessen, auch ohne aktives Suchprofil, und ist leer, wenn der Wohnort nicht gefunden wurde oder kein Ort der Stelle Koordinaten hat. Orte ohne Koordinaten zählen bei der Suche nach dem nächstgelegenen Ort nicht mit.
- Aufteilung: `Entfernungsmessung` liefert eine `Ortslage` (Wohnort bekannt, Stelle mit Koordinaten, Entfernung), `Ortsregel` prüft sie gegen Remote-Modus, Umkreis und Arbeitsmodell. `Suchprofilpruefung::sichtungsergebnis()` bekommt dafür zusätzlich den Jobsuchenden; `Sichtungsergebnis` trägt die Entfernung.
- „Ort ohne Koordinaten“ ist kein eigenes Feld: `Sichtung::istOrtOhneKoordinaten()` leitet es aus den Orten der Stelle ab (`Stelle::hatOrtMitKoordinaten()`); scheitert die Stelle am Ortskriterium, steht es zusätzlich im Filtergrund.
- Filtergründe (stehen vor den Keyword-Gründen, wie in der Tabelle in § 4.5): außerhalb „142 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt“; „remote oder hybrid“ mit „vor Ort“ im Umkreis „Arbeitsmodell vor Ort, 12 km entfernt (Umkreis 30 km)“ bzw. „Arbeitsmodell vor Ort, Ort ohne Koordinaten (gilt als im Umkreis 30 km)“; „nur remote“ „Arbeitsmodell unbekannt (nur remote), 142 km entfernt“, ohne Koordinaten „…, Ort ohne Koordinaten“, ohne Wohnort ohne Zusatz. Entfernungen ab 1.000 km mit Tausenderpunkt.
- Ohne Wohnort entfällt das Ortskriterium bei „remote oder hybrid“ ganz, also kommt dann auch „vor Ort“ durch (wörtlich nach § 4.5; die BA liefert „vor Ort“ ohnehin nie).
- Ein Suchprofil mit Umkreis-Pflicht, aber ohne Umkreis (über das Formular nicht möglich), zählt mit 0 km Umkreis.
- Migration `Version20261128060000`: Spalte `entfernung_km`; bestehende Sichtungen bleiben ohne Entfernung bis zum nächsten `app:sichten`.

Kleine Entscheidungen aus PR #54 (#42):
- Aufteilung: `Gehaltsregel`, `Vermittlerregel` und `Ausschlusslisten` (Firmen, Branchen) neben `Ortsregel` und `Keywordregel`; `Suchprofilpruefung` ist jetzt ein Service (bekommt die `Vermittlerregel` mit den Textmustern) und wird in `Sichten` injiziert.
- Textmuster als Parameter `vermittler_textmuster` in `config/vermittler_textmuster.yaml`, eingebunden über `config/services.yaml`. Vergleich nach Case-Folding und mit Leerraum als einem Leerzeichen (wie bei den Keywords); „davor kein Buchstabe und keine Ziffer“ prüft ein Lookbehind auf `\p{L}\p{N}`. Leere Muster werden ignoriert. Geprüft werden Beschreibung und Firma (wie geschrieben, nicht normalisiert) getrennt, der Titel nicht.
- Gehalt: Der obere Wert ist `gehalt_max`. Ist nur eine Untergrenze bekannt („ab …“), lässt die Stelle durch, weil kein angegebenes Gehalt unter dem Minimum liegt (die BA liefert immer beide Werte). Ein Gehalt gleich dem Minimum besteht; Mindestgehalt 0 oder leer prüft nichts.
- Filtergründe (nach Ort und Keywords, in der Reihenfolge der Tabelle in § 4.5): „Gehalt 38.000 € unter Minimum 50.000 €“, bei einer Spanne „Gehalt 35.000–45.000 € …“, nur Obergrenze „Gehalt bis 45.000 € …“, hochgerechnet „Gehalt 31.200 € (hochgerechnet) …“; „Vermittlerstelle (laut Quelle)“ (geht einem Textmuster vor) bzw. „Vermittlerstelle (Textmuster „…“)“ mit dem ersten treffenden Muster (Beschreibung vor Firma); „Firma „X“ ausgeschlossen“ und „Branche „X“ ausgeschlossen“ mit dem ersten treffenden Eintrag, wie im Suchprofil geschrieben.
- Firmen: Ein Eintrag, der normalisiert leer ist (z. B. nur „GmbH“), trifft nie. Branchen: gleich nach Case-Folding und mit überzähligem Leerraum entfernt.

Kleine Entscheidungen aus PR #55 (#43):
- `Zuordnungsergebnis.stelleGeaendert`: wahr bei neuer Stelle und bei jeder neuen Anzeige an einer bestehenden Stelle; bei einer bekannten Anzeige nur, wenn ein Ort dazukam, eine unbekannte Angabe (Beschreibung, Branche, Arbeitsmodell, Gehalt, Vermittlerstelle) einen Wert bekam, „Vermittlerstelle: ja“ ein „nein“ ersetzte oder die Stelle wieder ausgeschrieben ist. `zuletzt_gesehen`, URL, Veröffentlichung und Rohdaten der Anzeige zählen nicht. Eine bekannte BA-Anzeige, die nur aus der Suche kommt, ändert die Stelle deshalb in der Regel nicht.
- Eine Message `StellenSichten` (Liste von Stellen-IDs, ohne Dubletten) pro Abfrage: `BaLauf::zuordnen()` liefert sie, der Handler von `BaAnzeigenZuordnen` schickt sie an `async`, nachdem der Quellenlauf abgeschlossen ist. Ohne geänderte Stelle gibt es keine Message. Der Voll-Abgleich sichtet genauso; das Verschwinden von Anzeigen löst kein Sichten aus.
- `Sichten::stellenSichten()` sichtet die Stellen für jeden Jobsuchenden mit mindestens einem aktiven Suchprofil (`SuchprofilRepository::jobsuchendeMitAktivemSuchprofil()`), in Portionen zu 100 wie `alleSichten()`, auch nicht mehr ausgeschriebene. Unbekannte Stellen-IDs werden übersprungen. Wiederholt zugestellt berechnet sie die vorhandenen Sichtungen neu (neues `gesichtet_am`), legt aber keine Sichtung und keinen Verlaufseintrag doppelt an.
- `app:ba:lauf --sofort` und `app:ba:voll-abgleich --sofort` sichten nach jeder Abfrage direkt im Befehl und zeigen „Gesichtet: n Sichtungen, n neue Treffer, n zurückgefallen“.
- Der Handler schreibt die Zähler als Info ins Log, mit denselben Platzhaltern (`sichtungen`, `neueTreffer`, `zurueckgefallen`) wie der Handler von `NeuesSichten`. Beide Handler nutzen dieselbe Sichtung in `Sichten` (`portionsweiseSichten()`), es gibt keine zweite Prüflogik.

Kleine Entscheidungen aus PR #56 (#44):
- Message `NeuesSichten` (nur die ID des Jobsuchenden) an den Transport `async`; `NeuesSichtenMessageHandler` ruft `Sichten::alleSichten()` auf, wie `app:sichten`. Gibt es den Jobsuchenden nicht mehr, wird die Message ohne Fehler übersprungen (Info im Log). Der Handler schreibt die Zähler als Info ins Log.
- Geschickt wird in den Services nach dem Speichern, nicht im Controller: `SuchprofilBearbeitung` bei `anlegen`, `aendern`, `umschalten` und `loeschen` (immer, auch wenn sich beim Ändern nichts geändert hat), `KandidatenprofilBearbeitung::speichern()` nur, wenn sich Label oder Koordinaten des Wohnorts geändert haben (verglichen nach dem Zusammenfassen des Leerraums; ein Geocoder-Fehler, der die Koordinaten verliert, zählt als Änderung). `lebenslaufErsetzen()` schickt nichts.
- `KandidatenprofilBearbeitung::speichern()` liefert jetzt `KandidatenprofilGespeichert` (Geocodierung des Wohnorts und `wohnortGeaendert`) statt nur der Geocodierung.
- Reihenfolge: Weil die Message nur die ID trägt und der Handler den Stand bei der Verarbeitung liest, ergibt jede Reihenfolge denselben Endstand; überzählige Messages sichten noch einmal ohne Wirkung. Zusammengefasst oder entdoppelt wird nicht.
- Meldungen: an die Erfolgsmeldung der Suchprofile kommt „Deine Stellen werden neu gesichtet.“; beim Kandidatenprofil nur bei geändertem Wohnort „Weil sich der Wohnort geändert hat, werden deine Stellen neu gesichtet.“
- Test-Helfer `App\Tests\AsyncNachrichten` liest wartende Messages aus dem Transport `async`.

Kleine Entscheidungen aus PR #57 (#48):
- Knopf „Testlauf“ neben „Speichern“ im Formular (Neu und Bearbeiten), ohne eigene Route: Der Controller erkennt das Feld `testlauf` in der Anfrage, prüft das Formular wie beim Speichern und zeigt bei gültigen Angaben das Ergebnis unter dem Formular (HTTP 200, das Formular behält die Eingaben), bei ungültigen die Formularfehler (422). Der Knopf läuft ohne Turbo (`data-turbo="false"`), weil die Antwort keine Weiterleitung ist, und springt per `formaction` zum Ergebnis (`#testlauf`).
- Der Testlauf verlangt dieselben gültigen Angaben wie das Speichern, also auch einen Namen. Ob das Suchprofil aktiv ist, spielt keine Rolle.
- Service `App\Service\Sichtung\Testlauf`: baut aus den Angaben ein Suchprofil nur im Speicher und prüft es mit `Suchprofilpruefung::gescheiterteKriterien()` – derselben Methode, aus der `sichtungsergebnis()` die Filtergründe einer Sichtung bildet. Geprüft werden alle noch ausgeschriebenen Stellen (nicht die Treffer ab „Interessant“ wie beim neuen Sichten), portionsweise zu 200 mit ihren Orten; danach werden die Stellen vom EntityManager gelöst.
- Kriterien als Enum `Kriterium` in der Reihenfolge der Tabelle in § 4.5, mit Keywords und Ausschluss-Keywords sowie Firmen und Branchen getrennt: Ort, Keywords, Ausschluss-Keywords, Mindestgehalt, Vermittlerstelle, Ausgeschlossene Firmen, Ausgeschlossene Branchen. Eine Stelle zählt bei jedem Kriterium, an dem sie scheitert; pro Kriterium stehen die ersten 5 Stellen (nach ID) mit ihren Gründen zu diesem Kriterium.
- Feste Höchstzahlen: 50 durchkommende Stellen (`Testlauf::MAX_DURCHKOMMENDE`), nächstgelegene zuerst, ohne Entfernung am Ende, darunter „… und n weitere“; 5 Beispiele pro Kriterium (`Testlauf::MAX_BEISPIELE`). Entfernung ohne Wohnort oder Koordinaten: „–“; ohne gefundenen Wohnort ein Hinweis, dass das Ortskriterium entfällt.

Kleine Entscheidungen aus PR #58 (#45):
- `sichtung.verwerfgrund` (TEXT, nullable) kommt schon mit diesem Ticket statt mit #46, weil „Verwerfen“ ihn braucht (Feld steht im Datenmodell § 5). Migration `Version20261129150000`.
- Verwerfgrund: `Sichtung::standWechseln(nach, am, ?verwerfgrund)`; Ränder abgeschnitten, leer = keiner. Ein Verwerfgrund bei einem anderen Stand als „Verworfen“ wird abgelehnt (`InvalidArgumentException`, nichts geändert). Erneutes Verwerfen ersetzt den Grund ohne Verlaufseintrag; ein Wechsel weg von „Verworfen“ löscht ihn. Der Verwerfgrund steht nur an der Sichtung, nicht im Verlauf (wie im Datenmodell).
- Service `App\Service\Sichtung\Bewerbungsstandwechsel::wechseln()` setzt die Zeit aus der Uhr und speichert; ob der Treffer dem Jobsuchenden gehört, prüft der Controller.
- `TrefferlisteController` ersetzt `StartseiteController` (Route `/` heißt weiter `startseite`). Schnellaktionen `POST /treffer/{id}/interessant` und `POST /treffer/{id}/verwerfen` mit CSRF; fremde Sichtungen und Sichtungen ohne Treffer → 404, ungültiges Token → 403. Danach Weiterleitung (303) zur Liste mit denselben Filtern und derselben Seite und eine Meldung („„Titel“ bei Firma ist jetzt interessant.“ / „… ist verworfen.“). Der Knopf „Interessant“ fehlt bei Treffern auf „Interessant“, „Verwerfen“ bei verworfenen.
- Filter als GET-Parameter `suchprofil`, `stand` (Wert des Stands oder `alle`; fehlend oder unbekannt = „Neu“), `arbeitsmodell` (leer = alle, auch `unbekannt` wählbar), `nicht_mehr_ausgeschrieben=1`, dazu `seite` (Wertobjekt `Trefferfilter`). Nach einem fremden oder unbekannten Suchprofil wird nicht gefiltert. Der Suchprofil-Filter zeigt die Treffer, die das Suchprofil beim letzten Sichten bestanden haben (`bestandene_suchprofile`, per SQL `jsonb @>`), also keine manuell aufgenommenen oder solche, die es nicht mehr erfüllen; zur Auswahl stehen alle eigenen Suchprofile, auch inaktive.
- 50 Treffer pro Seite (`Trefferliste::PRO_SEITE`), Seite über die letzte hinaus zeigt die letzte. Sortierung: `treffer_seit` absteigend, bei Gleichstand die neuere Sichtung zuerst.
- Nächster Ort: der nächstgelegene mit Koordinaten (`Entfernungsmessung::naechsterOrt()`), sonst der erste Ort der Stelle; dazu die gespeicherte Entfernung der Sichtung und „+ n weitere Orte“. Arbeitsmodell steht immer in einer eigenen Zeile (auch „unbekannt“).
- Quellen: pro Quelle ein Link auf die zuletzt gesehene aktive Anzeige mit URL, in der Reihenfolge, in der die Quellen zur Stelle kamen. Lesbare Namen über den Twig-Filter `quelle` (`ba` → „BA“, unbekannte Kennungen unverändert); Gehalt über den Twig-Filter `gehalt` („55.000 €“, „50.000–60.000 €“, „ab …“, „bis …“, „(hochgerechnet)“, unbekannt „–“), beide in `App\Twig\StellenFilter`.
- Etiketten am Treffer: Bewerbungsstand, „nicht mehr ausgeschrieben“, „erfüllt Suchprofile nicht mehr“ (wenn beim letzten Sichten kein Suchprofil bestanden wurde, auch bei manuell aufgenommenen) und „manuell aufgenommen“.

Kleine Entscheidungen aus PR #60 (#47):
- `SichtungController` mit `GET /sichtungen` (`sichtungen`) und `POST /sichtungen/{id}/aufnehmen` (`sichtung_aufnehmen`, mit CSRF). Fremde Sichtungen → 404, ungültiges Token → 403. Nach dem Aufnehmen Weiterleitung (303) zurück auf die Sichtungen mit demselben Filter und derselben Seite und der Meldung „„Titel“ bei Firma ist jetzt ein Treffer.“; ist die Sichtung schon Treffer (z. B. doppelt abgeschickt), ändert sich nichts und die Meldung lautet „… ist schon ein Treffer.“.
- „Neueste zuerst“ heißt: nach `Stelle.erstmals_gesehen` absteigend, bei Gleichstand die zuletzt angelegte Sichtung. `gesichtet_am` taugt nicht, weil jedes neue Sichten es für alle Stellen gleichzeitig setzt.
- 50 Sichtungen pro Seite wie in der Trefferliste. Neben den verlangten Angaben stehen nächster Ort mit Entfernung und Gehalt, damit Orts- und Gehaltsgründe nachvollziehbar sind. Die Gründe eines Suchprofils stehen in einer Zeile, getrennt durch „ · “; eine gescheiterte Sichtung ohne Filtergründe (kein aktives Suchprofil beim Sichten) zeigt „kein aktives Suchprofil“.
- Filter „Gescheitert an Suchprofil“: alle eigenen Suchprofile (auch inaktive); eine Sichtung zählt, wenn in `filtergruende` ein Eintrag mit dieser `suchprofil_id` steht. Fremde oder unbekannte Suchprofile gelten wie kein Filter.
- Ein zurückgefallener Treffer steht noch auf „Neu“ und hat diesen Eintrag schon im Verlauf; „trotzdem aufnehmen“ fügt dann keinen weiteren hinzu, weil sich der Stand nicht ändert (wie beim automatischen Wieder-Treffer, `Sichtung::manuellAufnehmen()` aus #40).
- „Pro Quelle die zuletzt gesehene aktive Anzeige mit Link“ ist von `Trefferliste` nach `Stelle::anzeigenZumVerlinken()` gewandert und wird von Trefferliste und Sichtungen genutzt.

Kleine Entscheidungen aus PR #80 (#65):
- Interface `App\Service\Backup\DriveSpiegel` (`istEingerichtet()`, `spiegeln($behalten)`, `backups()`, `holen($datei)`) mit der Implementierung `RcloneDriveSpiegel`. rclone bekommt seine Konfiguration nur über Umgebungsvariablen (`RCLONE_CONFIG_GDRIVE_*`, `RCLONE_CONFIG_JOBFINDERCRYPT_*`) und `--config ""`, keine Konfigurationsdatei; Secrets stehen so nicht in der Prozessliste. Timeout 1 h pro rclone-Aufruf, Fehlertexte von rclone auf die letzten 2.000 Zeichen gekürzt.
- Vier Werte in `.env.local`: `BACKUP_DRIVE_ORDNER` (rclone-Pfad, z. B. `gdrive:jobfinder-backups`; ein lokales Verzeichnis geht auch, so testen Tests und CI), `BACKUP_DRIVE_TOKEN` (OAuth-Token, definiert das Remote `gdrive:` mit Scope `drive.file`), `BACKUP_DRIVE_PASSWORT` und `BACKUP_DRIVE_SALT` im Klartext; `rclone obscure` (über stdin) läuft bei jedem Aufruf. „Eingerichtet“ heißt: mindestens ein Wert gesetzt. Fehlt dann einer, scheitert der Upload mit dem Namen des fehlenden Werts (rot auf der Statusseite) statt still nichts hochzuladen.
- Spiegeln = `rclone copy` (nur Dateien nach dem Muster der wöchentlichen Backups, nur oberste Ebene) und danach `deletefile` für alles in Drive außer den neuesten 4 (nach Namen), statt `rclone sync`: Ein leeres oder neues Volume räumt Drive so nicht leer. Andere Dateien im Drive-Ordner bleiben unberührt.
- Gespiegelt wird nach dem lokalen Aufräumen, damit Drive dieselben 4 hält. Der `BackupLauf` wird nach dem Dump gespeichert (wie bisher) und nach dem Upload ein zweites Mal mit `drive_hochgeladen` (Zeitpunkt) oder `drive_fehler`; beide leer heißt „kein Upload“ (nicht eingerichtet oder Backup gescheitert).
- `app:backup` endet mit Fehlercode, wenn das Backup klappt, aber der Upload scheitert.
- Statusseite: Absatz in der Kachel „Backup“: „Google Drive nicht eingerichtet“, „eingerichtet, noch nichts hochgeladen“, „zuletzt hochgeladen am …“ oder rot „Upload … fehlgeschlagen“ mit Fehlertext und letztem erfolgreichem Upload. Maßgeblich ist der letzte Backup-Lauf mit Upload-Versuch; ein gescheitertes Backup danach ändert daran nichts.
- Neuer Befehl `app:backup:aus-drive [datei]`: listet die Backups in Drive bzw. holt eines entschlüsselt nach `/backups`; eingespielt wird weiter mit `app:backup:wiederherstellen`. So braucht das Zurückholen auf dem Server keine eigene rclone-Konfiguration.
- rclone kommt als statisches Binary aus dem offiziellen Image `rclone/rclone:${RCLONE_VERSION}` (`ARG RCLONE_VERSION=1.76.0` im `Dockerfile`, Stufe `rclone`), nicht aus Debian (zu alt) oder per Download. Die CI liest die Version aus dem `Dockerfile`, installiert dasselbe Binary im Job `composer check` (für `RcloneDriveSpiegelTest`) und prüft die Version im Dev- und Produktions-Image.
- `RcloneDriveSpiegelTest` läuft gegen das echte rclone mit einem crypt-Remote über einem temporären Verzeichnis und wird ohne rclone übersprungen. Der Docker-Smoke-Test sichert mit einem crypt-Remote unter `/tmp/drive-ci`, prüft, dass dort weder Backup-Namen noch ein `PGDMP`-Kopf stehen, holt das Backup mit `app:backup:aus-drive` zurück und spielt es ein.
- Wizard `bin/wizard-drive.sh`: Bibliotheksteil unverändert aus dem Skill `wizard` (englische Texte), Stufen deutsch. Anmeldung per `rclone config create gdrive drive scope=drive.file` mit einer temporären Konfiguration, aus der das Token gelesen wird. Die Werte landen in `var/wizard-drive.env` (Rechte 600), nicht in der `.env.local` des Projektordners, damit die lokale Entwicklung nicht nach Drive hochlädt. ShellCheck läuft in der CI über `bin/*.sh`.

Kleine Entscheidungen aus PR #78 (#66):
- Interface `App\Service\Heartbeat\HeartbeatPing` (`istEingerichtet()`, `pingen()`, wirft nie) mit der Implementierung `HealthchecksPing`; sie liest `HEARTBEAT_PING_URL` und schneidet Leerraum ab, nur Leerraum gilt als leer. Der `HeartbeatMessageHandler` pingt nach `flush()`, also erst, wenn der Zeitpunkt gespeichert ist.
- Timeout: `timeout` und `max_duration` je 5 s, damit auch ein langsam tröpfelnder Server den Worker höchstens 5 s aufhält. Erfolgreich ist jeder Status 2xx (Weiterleitungen folgt der HTTP-Client wie üblich).
- Die Warnung im Log nennt nur Schema und Host der Ping-URL; die geheime Check-ID wird auch aus der Fehlermeldung des HTTP-Clients entfernt.
- Statusseite: Zeile „Ping an healthchecks.io: eingerichtet“ bzw. „nicht eingerichtet (`HEARTBEAT_PING_URL` ist leer, siehe README)“ in der Kachel „Scheduler“. Ob der letzte Ping geklappt hat, zeigt sie nicht (steht im Log; healthchecks.io meldet Ausfälle selbst).

Kleine Entscheidungen aus PR #77 (#64):
- `SetupToken` liest `REGISTRIERUNG_SETUP_TOKEN` (fehlt die Variable, gilt sie als leer) und schneidet Leerraum am Rand ab, beim konfigurierten Wert wie bei der Eingabe; verglichen wird mit `hash_equals`.
- Ob das Token nötig ist, entscheidet `Registrierung::registrieren()` unter der Tabellensperre (erster Jobsuchender); das Feld zeigt der Controller nach `Registrierung::verlangtSetupToken()`. Ein falsches Token wirft `SetupTokenFalsch` und legt niemanden an; die Registrierung bleibt offen.
- Feld „Setup-Token“ als Passwortfeld (`autocomplete=off`) unter den Passwörtern. Fehlermeldungen am Feld: leer „Bitte das Setup-Token angeben.“ (422), falsch „Das Setup-Token stimmt nicht.“ (422), gedrosselt „Zu viele Fehlversuche mit dem Setup-Token. Bitte in einer Minute erneut versuchen.“ (429).
- Drosselung mit eigenem Limiter `setup_token` (`fixed_window`, 5 pro Minute, Schlüssel ist die Client-IP aus `Request::getClientIp()`). Jeder abgeschickte Versuch mit Token zählt, ein Erfolg setzt den Zähler zurück; leere Eingaben scheitern schon an der Prüfung des Formulars und zählen nicht. Ist der Zähler voll, wird auch das richtige Token abgewiesen, bis die Minute um ist.

Kleine Entscheidungen aus PR #79 (#67):
- Kopfnavigation nur per CSS, ohne Menüknopf und ohne JavaScript: Passt die Navigation nicht neben „Jobfinder“, rutscht sie in eine eigene Zeile und bricht selbst um (`flex-wrap`, Zeilenabstand 0,5rem). Lange E-Mail-Adressen brechen um (`overflow-wrap: anywhere`). Unter 40rem ist der seitliche Innenabstand der Kopfzeile 1rem statt 1,5rem. Bei 1280 px Breite ist jede Seite pixelgleich wie vorher (alle Seiten vorher und nachher verglichen).
- Zwei Stellen im Inhalt ragten bei 390 px ebenfalls über den Rand und sind mit behoben, weil das Ziel des Tickets jede Seite ohne seitliches Scrollen ist: Beim „Verwerfen“ in Trefferliste und Sichtungen rutscht der Knopf unter das Feld für den Verwerfgrund, und das Dateifeld für den Lebenslauf (Kandidatenprofil) hat keine Mindestbreite mehr. Sonst ist an den Seiten nichts umgestaltet.

Kleine Entscheidungen aus PR #59 (#46):
- `DetailansichtController` mit `GET /treffer/{id}` (`treffer_detail`), `POST /treffer/{id}/stand` und `POST /treffer/{id}/notizen` (beide mit CSRF, eigenes Token je Formular). Fremde Sichtungen und Sichtungen ohne Treffer → 404 (auch beim Anzeigen), ungültiges Token → 403, ein unbekannter Stand → 400. Nach dem Speichern Weiterleitung (303) zurück auf die Detailansicht mit Meldung („„Titel“ bei Firma steht jetzt auf „Beworben“.“ bzw. „Notizen gespeichert.“).
- Stand: ein Auswahlfeld mit allen sieben Ständen und ein Textfeld „Verwerfgrund“ (vorbelegt mit dem bisherigen Grund). Ein neu eingegebener Verwerfgrund bei einem anderen Stand als „Verworfen“ ändert nichts und ergibt eine Fehlermeldung; der unveränderte vorbelegte Grund verfällt beim Wechsel weg von „Verworfen“ ohne Fehler. Erneut „Verworfen“ ohne Grund entfernt den Grund (wie bei `Sichtung::standWechseln()`).
- `sichtung.notizen` (TEXT, nullable, Migration `Version20261201234348`). `Sichtung::notizenSetzen()`: Ränder abgeschnitten, leer = keine Notizen; der neue Text ersetzt den alten, ohne Verlauf.
- Orte: `Entfernungsmessung::orteMitEntfernung()` misst jeden Ort einzeln (Haversine, gerundet wie die Entfernung der Sichtung) und liefert `OrtMitEntfernung`; nächstgelegener zuerst, Orte ohne Entfernung (kein Wohnort oder keine Koordinaten) danach in ihrer Reihenfolge, mit „Entfernung unbekannt“. Anzeige als „PLZ Ort · n km“.
- Anzeigen: alle Anzeigen der Stelle in der Reihenfolge, in der sie zur Stelle kamen, auch verschwundene (Etikett „verschwunden seit …“); ohne URL „(ohne Link)“, ohne Datum „Veröffentlichung unbekannt“.
- Bestandene Suchprofile: die eigenen Suchprofile aus `bestandene_suchprofile` nach Namen; gelöschte fehlen. Keins → „erfüllt Suchprofile nicht mehr“ (wie in der Trefferliste, auch bei manuell aufgenommenen).
- Verlauf als Tabelle, neuester Wechsel zuerst; der erste Eintrag hat „–“ als „von“. Beschreibung als Text mit Zeilenumbrüchen (`white-space: pre-line`), nie als HTML.
- Layout: zwei Spalten (links Angaben, Orte, Anzeigen, Beschreibung; rechts Bewerbungsstand mit Verlauf und Notizen), unter 52rem eine Spalte.

Kleine Entscheidungen aus PR #76 (#63):
- `Dockerfile` in Stufen: `base` (PHP, Erweiterungen, Nginx, Supervisor, PostgreSQL-Client), `build` (Composer, `composer install --no-dev`, Autoloader mit `--classmap-authoritative`, `auto-scripts`, `asset-map:compile`), `prod` und `dev`. `compose.yaml` wählt die Stufe `dev` ausdrücklich (`target: dev`); sonst ist das Dev-Setup unverändert.
- Das Produktions-Image enthält weder Composer noch Entrypoint mit `composer install`. Der Code gehört root, nur `var/` gehört `www-data`. PHP mit `php.ini-production` und `opcache.validate_timestamps = 0` (`docker/php/prod.ini`).
- `tests`, `docs` und `.github` stehen in `.dockerignore`, sie fehlen also im Image (das Dev-Setup bindet den Projektordner ohnehin ein).
- Die Caddy-Konfiguration steht in `compose.prod.yaml` selbst (`configs` mit `content`), damit auf dem Server nur `compose.prod.yaml` und `.env.local` liegen. `CADDY_GLOBAL_OPTIONS` (optional) nimmt globale Caddy-Optionen auf, z. B. `local_certs` im CI-Smoke-Test. Image `caddy:2-alpine`, zusätzlich Port 443/udp für HTTP/3, Antworten komprimiert (`encode zstd gzip`).
- Auch die Werte für `compose.prod.yaml` selbst (Domain, Image, Tag, Datenbank-Passwort) kommen aus `.env.local` (`COMPOSE_ENV_FILES=.env.local` oder `--env-file .env.local`); es gibt keine zweite Datei. `DATABASE_URL` setzt `compose.prod.yaml` aus `POSTGRES_USER`, `POSTGRES_PASSWORD` und `POSTGRES_DB` zusammen, `DEFAULT_URI` aus `JOBFINDER_DOMAIN`. Das Passwort steht unkodiert in der URL, deshalb nur Buchstaben und Ziffern (README). Standard-Image `ghcr.io/sproxs/jobfinder:main`.
- Vom PO bestätigt (07.12.2026, Option A in PR #76), im Konzept § 4.10 nachgezogen: neue Umgebungsvariable `TRUSTED_PROXIES` (`framework.trusted_proxies`, Header `X-Forwarded-For`, `-Proto`, `-Host`), in `.env` leer. `compose.prod.yaml` setzt die privaten Netze (127.0.0.1, 10/8, 172.16/12, 192.168/16), aus denen Caddy kommt; `app` veröffentlicht keinen Port. Ohne das erzeugte Symfony hinter Caddy http-URLs, setzte keine sicheren Cookies und drosselte Anmeldeversuche und Fehlversuche mit dem Setup-Token für alle gemeinsam (alle Anfragen kämen von Caddys IP).
- Logs: Treiber `json-file`, höchstens 3 Dateien à 10 MB pro Container.
- Projektname in `compose.prod.yaml` fest `jobfinder`, damit Container und Volumes auf dem Server unabhängig vom Ordner gleich heißen. Lokal neben dem Dev-Setup (das ebenfalls `jobfinder` heißt) deshalb mit `-p jobfinder-prod` starten (README).
- `app` hat in Produktion keinen Healthcheck und `caddy` wartet nur auf den Start von `app`; Migrations laufen von Hand bzw. künftig im Deploy-Skript (#69), `worker` und `scheduler` warten wie bisher darauf.
- CI: Job „Produktions-Image Smoke-Test“ baut mit Buildx und GitHub-Actions-Cache, prüft den Inhalt des Images (APP_ENV, kein Composer, keine Dev-Pakete, keine Secrets in den Umgebungsvariablen des Images), dass nur Caddy Ports veröffentlicht und alle Dienste rotierte Logs haben, startet `compose.prod.yaml`, migriert und prüft per HTTPS über Caddy die Anmeldeseite, die Weiterleitung auf `https://…/anmelden` (`TRUSTED_PROXIES`), die Umleitung von http auf https und ein kompiliertes Asset sowie Worker und Scheduler. Der Job „Image in die Registry“ läuft nur bei Push auf `main` und erst, wenn alle drei Prüf-Jobs grün sind; er baut aus dem Cache neu und pusht `sha-<7 Zeichen>` und `main`.

Vom PO bestätigt (PR #36, #14), im Konzept § 4.3 und § 5 nachgezogen:
- `veroeffentlichtseit` wird pro Abfrage berechnet (gleicher `BaAbfrage::schluessel()`, ohne Rücksicht auf Groß/Kleinschreibung), nicht global für den Lauf. Dafür speichert `QuellenLauf` das Feld `abfrage_schluessel` (nullable, Index auf `quelle, art, abfrage_schluessel`).
- „Erfolgreich“ heißt abgeschlossen ohne Fehler, auch wenn Seitenlimit oder 10.000er-Grenze gegriffen haben. Offene und abgebrochene Läufe zählen nicht.

Vom PO entschieden (PR #31, #10), im Konzept § 4.4 und § 5 nachgezogen:
- Neues Feld `Anzeige.verschwunden_seit` (nullable; null = aktiv) für den Status, den das Ticket verlangt. Es bleibt wie `Stelle.nicht_mehr_ausgeschrieben_seit` beim ersten Verschwinden stehen. Wird die Anzeige wieder geliefert, ist sie wieder aktiv.
- Ein Ort ist schon da, wenn das Label ohne Groß/Kleinschreibung und überzähligen Leerraum gleich ist und die PLZ gleich ist; fehlt die PLZ auf einer Seite, entscheidet das Label. Ein bestehender Ort wird nicht geändert (auch keine Koordinaten nachgetragen).
- Bestehende Stelle: Angaben werden ergänzt, nicht überschrieben. Beschreibung, Branche, Arbeitsmodell, Gehalt und Vermittlerstelle kommen nur aus der Anzeige, wenn die Stelle sie noch nicht kennt; „Vermittlerstelle: ja“ einer Anzeige setzt sich immer durch. Firma und Titel der Stelle ändern sich durch die Zuordnung nie.

Vom PO entschieden (PR #18): Technische Fehler bei Nominatim (Netz, 429/5xx, kaputte Antwort) ergeben „unbekannt“, werden aber nicht gecacht; nur „kein Treffer“ wird dauerhaft gecacht.

## Bekannte Lücken

- Sessions liegen im Dateisystem des Containers (PHP-Standard `/tmp`). Nach jedem Neustart von `app`, also nach jedem Deployment, muss man sich neu anmelden.
- In Produktion schreibt Monolog jede Deprecation als JSON-Zeile nach stderr (Handler `deprecation` aus dem Symfony-Rezept), bei Konsolenbefehlen und Anfragen; das bläht die (rotierten) Docker-Logs auf.
- Das Paket `ghcr.io/sproxs/jobfinder` ist privat; der Server braucht zum Ziehen ein Token mit `read:packages` (`docker login ghcr.io`, Einrichtung mit #68). Es gibt nur ein amd64-Image.
- Antworten von Arbeitnow, Adzuna und die Alert-Mails sind nicht live geprüft (`docs/quellen.md`, „Noch nicht verifiziert“). Die BA ist geprüft (#7).
- Die Anonymisierung erkennt Namen nur in typischen Wendungen. Neue Fixtures aus echten Antworten muss ein Mensch vor dem Commit durchsehen (`app:ba:probe` erinnert daran).
- Unter Windows ohne Docker (PHP direkt auf dem Host) schlagen die beiden Tests von `PasswortZuruecksetzenCommandTest` fehl: Symfony liest verdeckte Eingaben dort nicht aus dem Test-Input. Im Container und in der CI laufen sie.
- Tickets für M4–M6 sind noch nicht geschrieben. M4 wird geplant, sobald der Betrieb läuft (#74).
- Die Doku ist dem Code voraus: Betrieb auf dem VPS mit automatischem Deployment (§ 4.10, ADR 0004) gibt es erst mit #68 und #69. Produktions-Image und `compose.prod.yaml` gibt es (#63), auf einem Server laufen sie noch nicht.
- Seit #39 gehen die BA-Abfragen vom Wohnort statt vom Ort des Suchprofils aus; damit ändern sich die Abfrage-Schlüssel (`abfrage_schluessel`). Anzeigen, die nur zu den alten Abfragen gehören (`AbfrageAnzeige`), werden deshalb nicht mehr als verschwunden erkannt. Dasselbe passiert künftig, wenn der Jobsuchende seinen Wohnort ändert.
- Ändert sich der Wohnort, laufen die Abfragen erst ab dem nächsten Lauf mit dem neuen Wohnort; neu gesichtet werden sofort nur die schon bekannten Stellen.
- Die Nominatim-Drossel gilt pro Prozess. Laufen Worker und Konsolenbefehl gleichzeitig, können es zusammen mehr als 1 Anfrage/s werden (wichtig ab asynchronem Geocoding).
- Einträge mit „kein Treffer“ im Ortscache werden nie neu angefragt.
- Quellenläufe werden nie gelöscht; die Tabelle `quellen_lauf` wächst mit jedem Lauf.
- Fehlgeschlagene Messages lassen sich nur per Konsole ansehen und erneut ausführen, nicht auf der Statusseite.
- Auf der Statusseite fehlen noch LLM-Verbrauch (M4) und unverarbeitete Mails (M6).
- Google Drive ist angebunden (#65), aber erst eingerichtet, wenn der PO den Wizard ausgeführt und die Werte auf dem Server eingetragen hat (#72). Bis dahin liegen die Backups nur im Volume; `docker compose down -v` löscht sie mit der Datenbank.
- Der Wizard `bin/wizard-drive.sh` ist nicht von Anfang bis Ende gelaufen (braucht ein Google-Konto und einen Browser); geprüft sind ShellCheck, die Anmelde-URL von `rclone config create` (Scope `drive.file`) und die rclone-Befehle mit einem lokalen crypt-Remote. Der erste echte Lauf ist Teil von #72.
- Widerruft Google das Token (z. B. nach Passwortwechsel oder wenn der Zugriff im Google-Konto entfernt wird), scheitern die Uploads rot auf der Statusseite; Abhilfe: Wizard erneut ausführen, Stufe „Google-Konto verbinden“ (Passwort und Salt bleiben). rclone nutzt seine eigene OAuth-Client-ID, deren Kontingent sich alle rclone-Nutzer teilen.
- Werden Passwort oder Salt geändert, sind die vorhandenen Backups in Drive nicht mehr lesbar und werden auch nicht mehr aufgeräumt (rclone überspringt Namen, die es nicht entschlüsseln kann).
- Der Upload läuft im Worker direkt nach dem Dump in derselben Message; ein langsamer Upload hält den Worker entsprechend auf (höchstens 1 h pro rclone-Aufruf).
- Wiederherstellen stoppt Worker und Scheduler nicht selbst; das steht nur im README und in der Rückfrage des Befehls.
- Unter Docker Desktop für Windows braucht PHPUnit rund 12 Minuten (vor allem die Controller-Tests); `composer check` bricht dann nach Composers Standard-Timeout von 300 s ab. Lokal hilft `docker compose exec -u www-data -e COMPOSER_PROCESS_TIMEOUT=0 app composer check`; in der CI tritt das nicht auf.
- Worker und Scheduler laden geänderten Code erst nach einem Neustart (`docker compose restart worker scheduler`) oder spätestens nach einer Stunde.
- Der Zustand des Zeitplans liegt in `cache.app`; `cache:clear` setzt ihn zurück, der Zeitplan beginnt dann neu. Ein Backup, dessen Termin dabei verpasst wurde, wird nicht nachgeholt; es zählt erst der nächste Termin.
- Die Drosselung des Setup-Tokens zählt je Client-IP. Hinter einem Reverse-Proxy ohne vertrauenswürdige Proxys (`trusted_proxies`) sehen alle Anfragen die IP des Proxys und teilen sich einen Zähler; das bremst nur die erste Registrierung und ist mit #63 erledigt, sobald die Proxys konfiguriert sind.
- Ob der letzte Ping an healthchecks.io geklappt hat, steht nur im Log des Workers, nicht auf der Statusseite. Konto und Check bei healthchecks.io richtet der PO ein (#73).
- Admin-Rechte lassen sich nur über die Datenbank vergeben oder entziehen; eine Nutzerverwaltung gibt es nicht.
- Der Wohnort wird beim Speichern synchron geocodiert. Ist der Ort nicht im Ortscache und hängt Nominatim, wartet das Speichern bis zu 10 s (Timeout).
- Kein OCR: Gescannte PDFs ohne Textebene werden abgelehnt, der Lebenslauf muss dann als Text eingefügt werden.
- Bei PDFs mit Spalten oder Tabellen kann der Text in anderer Reihenfolge ankommen (nur mit synthetischem PDF getestet); nachbessern geht von Hand auf der Bestätigungsseite.
- Die Vermittler-Textmuster lassen sich nur in `config/vermittler_textmuster.yaml` ändern (nicht in der UI). Worker und Scheduler sehen eine geänderte Liste erst nach einem Neustart; bestehende Sichtungen ändern sich erst beim nächsten neuen Sichten (`app:sichten` oder eine Änderung an Suchprofil oder Wohnort) oder wenn sich die Stelle beim Zuordnen ändert.
- Branchen kennt bisher keine Quelle (die BA liefert keine); ausgeschlossene Branchen greifen deshalb noch nie.
- Orte ohne Koordinaten werden nicht geocodiert (kommt in M5 mit Arbeitnow); solche Stellen gelten bis dahin als im Umkreis. Die Entfernung ist Luftlinie, keine Fahrstrecke.
- Der Testlauf läuft synchron in der Anfrage und braucht etwa 0,25 ms pro noch ausgeschriebener Stelle (gemessen mit vervielfältigten echten BA-Antworten aus `tests/Fixtures/ba/`: 10.000 Stellen 2,5 s, 30.000 Stellen 7,5 s, Speicher gleichbleibend um 35 MB). Bei sehr vielen Stellen wird er entsprechend langsam; einen Fortschritt oder Abbruch gibt es nicht.
- Die Sichtungen lassen sich nur nach dem gescheiterten Suchprofil filtern; eine Volltextsuche gibt es nicht (#47, nicht im Umfang). Ein manuell aufgenommener Treffer lässt sich nicht wieder zur bloßen Sichtung machen.
- Die Detailansicht zeigt weder Bewertung noch „Neu bewerten“ (M4) noch „ist eigene Stelle“ (M5).
- Die Trefferliste lädt pro Seite zwei Abfragen (IDs per SQL, dann Treffer samt Stelle, Orten und Anzeigen); bei Stellen mit sehr vielen Orten und Anzeigen wird die zweite groß. Gemessen ist das noch nicht.
- Jede Änderung an Suchprofil oder Wohnort sichtet alle noch ausgeschriebenen Stellen des Jobsuchenden neu, auch mehrere Änderungen kurz hintereinander je einmal (keine Entdoppelung). Bei vielen Stellen kostet das Worker-Zeit; gemessen ist es noch nicht.
- Jobsuchende ohne aktives Suchprofil bekommen beim Sichten nach dem Zuordnen keine Sichtung. Legen sie ein Suchprofil an oder aktivieren eines, holt das neue Sichten (#44) das für alle noch ausgeschriebenen Stellen nach; Stellen, die bis dahin nicht mehr ausgeschrieben sind, bekommen nie eine.
- Stellen, die vor #43 zugeordnet und seitdem nicht geändert wurden, werden erst beim nächsten neuen Sichten gesichtet (`app:sichten` oder eine Änderung an Suchprofil oder Wohnort).
- Der Quellenlauf wird abgeschlossen, bevor `StellenSichten` an den Worker geht. Scheitert genau dieses Senden, wiederholt der Messenger die Zuordnung, die dann am abgeschlossenen Lauf nichts mehr tut; die Stellen werden erst bei ihrer nächsten Änderung oder beim nächsten neuen Sichten (`app:sichten` oder eine Änderung an Suchprofil oder Wohnort) gesichtet.
- Findet ein Lauf dieselbe Stelle über mehrere Abfragen, wird sie mehrmals gesichtet (ohne Wirkung außer `gesichtet_am`).
- Übersprungene Anzeigen (z. B. Details HTTP 404) und der Grund eines unvollständigen Laufs ohne Fehler (Seitenlimit) stehen nur im Log, nicht im `QuellenLauf`.
- Wird die Zuordnung eines Laufs wiederholt, nachdem ein Teil schon gespeichert war, zählen die schon angelegten Anzeigen als aktualisiert statt neu.
- `veroeffentlichtseit` hat keine Obergrenze; nach langer Pause wird das Zeitfenster entsprechend groß (begrenzt durch das Seitenlimit).
- Schlägt der Detail-Abruf einer neuen Anzeige vorübergehend fehl (Timeout, 5xx), wird sie in diesem Lauf übersprungen und erst wieder geholt, wenn eine spätere Suche sie liefert.
- Bekannte BA-Anzeigen bekommen nie neue Details; Änderungen an Beschreibung oder Vermittler-Flags nach dem ersten Abruf kommen nicht an.
- Das Standard-Seitenlimit des regulären Laufs (10 Seiten à 100, also 1.000 Anzeigen) macht Abfragen mit mehr Treffern unvollständig; der Voll-Abgleich nimmt sein eigenes Limit (bis 10.000).
- Ändert sich der Bestand der BA, während eine aufgeteilte Abfrage gelesen wird, und fallen dabei Anzeigen weg, erreichen die Teilabfragen `maxErgebnisse` nicht mehr; die Abfrage bleibt dann unvollständig und es verschwindet nichts (in der Probe: 1 von 140 Teilabfragen, ein Treffer). Wie oft das im Voll-Abgleich passiert, zeigt erst der Betrieb.
- Lässt sich eine Teilabfrage auch nach `befristung` und `berufsfeld` nicht unter 10.000 Treffer bringen, bleibt die Abfrage unvollständig (bei „Mitarbeiter“ deutschlandweit hat das größte Berufsfeld 3.635 Treffer).
- `Anonymisierung` ist nicht in jedem Fall ein Fixpunkt: Aus „Frau Muster ASG-Hausmeisterservice“ macht ein zweiter Durchlauf „Frau Muster“ (die Anrede verschluckt das nächste Wort mit Großbuchstaben). Aufgefallen in einer Rohantwort der Aufteilungsprobe, betrifft dort nur die inzwischen ersetzte Facette `arbeitgeber`.
- Anzeigen, die vor #15 gespeichert wurden, gehören noch zu keiner Abfrage. Sie können erst verschwinden, nachdem ein Lauf ihrer Abfrage sie einmal gefunden hat; sind sie vorher schon weg, bleiben sie aktiv.
- Gehört eine Anzeige nur zu einer Abfrage, die nicht mehr läuft (Suchprofil gelöscht, geändert oder deaktiviert), wird sie nie mehr als verschwunden erkannt.
- Die Statusseite zeigt die Zahl verschwundener Anzeigen eines Voll-Abgleichs noch nicht; sie steht im `QuellenLauf` und in der Ausgabe von `app:ba:voll-abgleich --sofort`.
- Beim ersten Voll-Abgleich sind alle älteren Anzeigen einer Abfrage neu und bekommen je einen Detail-Abruf (1 s Abstand); bei großen Abfragen dauert die Message entsprechend lang, und die Einträge der Suche reisen mit (bei 10.000 Anzeigen etwa 15 MB in `messenger_messages`).
- Verschieben sich Anzeigen zwischen zwei Seiten (neue oder gelöschte Anzeigen während des Blätterns), kann eine Anzeige doppelt kommen oder fehlen. Doppelte fängt die Zuordnung über Quelle und externe ID ab.
- Die Normalisierung kennt keine Binnen-I-Formen („EntwicklerIn“), weil sie sich nicht sicher von Namen wie „LinkedIn“ unterscheiden lassen. Doppelformen wie „Kaufmann/-frau“ und Ortsangaben im Titel („Area Manager, München“) bleiben stehen; solche Stellen verschmelzen nicht mit Varianten ohne diese Angaben.
- Klammerzusätze fallen ganz weg: „(Junior) Software Developer“ und „Software Developer“ derselben Firma werden eine Stelle (so im Konzept § 4.4 vorgesehen; Trennen kommt später).
- Die Zuordnung beachtet noch keine Trennregel: Eine getrennte Stelle kann über den Fingerprint wieder Anzeigen bekommen (Trennen kommt in M5).
- Die Zuordnung speichert jede Anzeige einzeln; bei großen Läufen (Voll-Abgleich) kann das langsam werden.

## Offene Fragen

Keine. Funkstille-Startwert, Hosting, Backup-Ziel, Postfach und SMTP hat der PO am 29.11.2026 entschieden (Konzept § 8).
