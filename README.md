# Jobfinder

Sammelt laufend Stellenanzeigen aus mehreren Quellen, prüft sie gegen eigene Suchprofile und bewertet die Treffer gegen das eigene Kandidatenprofil.

- Konzept: `docs/konzept-phase-1.md`
- Glossar: `CONTEXT.md`
- Betrieb, bekannte Lücken, offene Fragen: `PROGRESS.md`
- Regeln für die Umsetzung: `CLAUDE.md`

## Voraussetzungen

Docker mit Docker Compose v2. PHP und Composer auf dem Host sind nicht nötig.

Das Image bringt neben PHP und Nginx diese Programme mit (Produktions- und Dev-Image, `Dockerfile`):

- **PostgreSQL-Client 18** (`pg_dump`, `pg_restore`, `psql`) für die Backups,
- **rclone** für die Backups in Google Drive,
- **qpdf** (Debian-Paket) zum Zusammenfügen der Bewerbungsmappe als eine PDF (#217, Konzept § 4.11). Bilder werden vorher mit `setasign/fpdf` zu je einer A4-Seite, PNGs dafür mit der PHP-Erweiterung **gd** neu geschrieben (im Dev- und Produktions-Image).

Wer PHPUnit ohne Image direkt auf dem Host laufen lässt, braucht dafür `qpdf` im `PATH` (wie die CI, die es per `apt-get` installiert) und die PHP-Erweiterung `gd`.

## Starten

```bash
docker compose up -d --build
```

Beim ersten Start installiert der `app`-Container die Composer-Abhängigkeiten, das dauert ein paar Minuten (`docker compose logs -f app`). Danach läuft die Startseite unter http://localhost:8080.

| Container | Inhalt |
|---|---|
| `app` | PHP 8.5 (php-fpm, Stufe `dev` im `Dockerfile`); der Projektordner ist nach `/app` eingebunden. Installiert beim ersten Start die Composer-Abhängigkeiten |
| `web` | Nginx aus demselben Image: liefert `public/` aus und reicht PHP-Anfragen an `app` weiter. Einziger Container mit dem Port der App (`APP_PORT`); solange `app` noch installiert, antwortet er mit 502 |
| `worker` | Messenger-Consumer für den Transport `async` (gleiches Image wie `app`) |
| `scheduler` | Arbeitet den Zeitplan aus `src/Schedule.php` ab und reicht fällige Aufgaben an den Worker weiter |
| `db` | PostgreSQL 18, Daten im Volume `db_data` |
| `mailpit` | Mail-Catcher nur für die Entwicklung: fängt alle Mails ab, statt sie zu verschicken; ansehen unter http://localhost:8025 (siehe „Mailversand“) |

Die Datenbank-Backups liegen im Volume `backups` (in den Containern unter `/backups`), siehe „Backups“.

`worker` und `scheduler` starten erst, wenn `app` mit `composer install` fertig ist, und warten dann, bis die Datenbank migriert ist (Log: „Warte auf die Datenbank-Migrationen …“).

Anpassen per Umgebungsvariable beim Start:

- `APP_PORT`: Port auf dem Host (Standard `8080`). Wer ihn ändert, setzt in `.env.local` auch `DEFAULT_URI=http://localhost:<port>`, sonst zeigen die Links in den Mails auf den falschen Port
- `MAILPIT_PORT`: Port der Oberfläche des Mail-Catchers auf dem Host (Standard `8025`)
- `APP_UID` / `APP_GID`: deine Nutzer-ID, damit Dateien im Projektordner dir gehören (Standard `1000`). Weicht deine ab: `APP_UID=$(id -u) APP_GID=$(id -g) docker compose up -d --build`

Stoppen mit `docker compose down`. `docker compose down -v` löscht die Datenbank **und die Backups** (beides sind Volumes).

## Konfiguration

`.env` enthält nur Platzhalter. Eigene Werte und Secrets gehören in `.env.local` (wird nicht eingecheckt), zum Beispiel:

```dotenv
APP_SECRET=<zufälliger Wert, z. B. aus: openssl rand -hex 16>
```

Weitere Einstellungen in `.env`:

- `MAILER_DSN`, `MAILER_ABSENDER`: Mailversand, siehe „Mailversand“ unten
- `REGISTRIERUNG_SETUP_TOKEN`: Setup-Token für die erste Registrierung. Ist es gesetzt, zeigt die Registrierung, solange es noch keinen Nutzer gibt, ein Feld „Setup-Token“; nur wer das Token kennt, wird der erste Nutzer und damit Admin. Fehlversuche werden gedrosselt (5 pro Minute je IP). Ab dem zweiten Nutzer spielt es keine Rolle mehr. Leer (Standard) = ohne Token, wie lokal üblich. Auf einem öffentlich erreichbaren Server immer in `.env.local` setzen, z. B. mit `openssl rand -hex 24`.
- `BA_VOLL_ABGLEICH_ZEITPLAN`: wann der wöchentliche BA-Voll-Abgleich läuft, englischer Wochentag und Uhrzeit (Standard `saturday 03:00`); muss mindestens eine Stunde vom Backup entfernt liegen, sonst startet der Scheduler nicht
- `HEARTBEAT_PING_URL`: Ping-URL eines Checks bei healthchecks.io (z. B. `https://hc-ping.com/<check-id>`). Der Heartbeat ruft sie alle 5 Minuten per GET auf (Timeout 5 s); bleibt der Ping aus, schickt healthchecks.io eine Mail. Ein fehlgeschlagener Ping wird nicht wiederholt, nur im Log gewarnt (ohne die geheime Check-ID). Die Check-ID steht in keinem Log-Eintrag, auch nicht in den Anfragen des HTTP-Clients (`GET https://hc-ping.com/***`). Leer (Standard) = kein Ping. Die URL ist ein Secret und gehört nur in `.env.local`. Die Statusseite zeigt, ob der Ping eingerichtet ist.
- `ALERT_POSTFACH_HOST`, `ALERT_POSTFACH_PORT` (Standard `993`), `ALERT_POSTFACH_BENUTZER`, `ALERT_POSTFACH_PASSWORT`, `ALERT_DOMAIN`: Postfach für die Alert-Adressen (Konzept § 4.3, #250), IMAP über TLS, und die Domain der Alert-Adressen, für die das Postfach per Catch-all alle Mails annimmt (#248). Nur in `.env.local`, auf dem Server eingetragen von `bin/wizard-server.sh` (Stage 7; das Passwort steht dort in einfachen Anführungszeichen). Fehlt einer der Werte (Standard), ist die Funktion aus: Die Einstellungen zeigen keine Alert-Adresse und das Postfach wird nicht gelesen. Sonst liest der Worker das Postfach alle 30 Minuten (sofort: `bin/console app:alert-postfach:lesen`), höchstens 100 Mails je Lauf, Mails über 2 MB nur mit Absender und Betreff. Mails an unbekannte Adressen, wartende Konten und Konten in der Löschfrist löscht er ungelesen, alle anderen hebt er, bis es Parser gibt (#251–#253), verschlüsselt als nicht erkannte Mail auf (braucht `LLM_KEY_SCHLUESSEL`; ohne ihn bleiben die Mails im Postfach und der Lauf endet mit Fehler). Jeder Lauf steht als Quellenlauf `alert-postfach` auf der Statusseite.
- `DATENSCHUTZ_NAME`, `DATENSCHUTZ_ANSCHRIFT`, `DATENSCHUTZ_EMAIL`: Name, Anschrift (eine Zeile) und E-Mail des Verantwortlichen auf der öffentlichen Seite `/datenschutz`. Nur in `.env.local`, weil das Repo öffentlich ist; leer (Standard) = die Seite zeigt dort „noch nicht hinterlegt“. Die Adresse der Seite (`https://<domain>/datenschutz`) gehört im Google-Zustimmungsbildschirm unter „Branding“ in das Feld für die Datenschutzerklärung.
- `BACKUP_ZEITPLAN`: wann das wöchentliche Backup läuft, englischer Wochentag und Uhrzeit (Standard `sunday 03:00`, Zeitzone Europe/Berlin)
- `BACKUP_VERZEICHNIS`: wohin die Dumps geschrieben werden (Standard `/backups`, das Volume `backups`)
- `BACKUP_DRIVE_ORDNER`, `BACKUP_DRIVE_TOKEN`, `BACKUP_DRIVE_CLIENT_ID`, `BACKUP_DRIVE_CLIENT_SECRET`, `BACKUP_DRIVE_PASSWORT`, `BACKUP_DRIVE_SALT`: verschlüsselte Backups in Google Drive (nur in `.env.local`, leer = kein Upload), siehe „Backups in Google Drive“
- Einen API-Key des Servers für das LLM gibt es nicht (ADR 0006): Jeder Jobsuchende hinterlegt in den Einstellungen seinen eigenen Anthropic-API-Key (Anthropic-Console, „API Keys“), und jeder LLM-Call (Bewertung, Vorausfüllen, Testanfrage) geht mit dem Key des Jobsuchenden raus, für den er stattfindet. Ausnahme ist die KI-Freigabe (ADR 0008): Ein Admin kann in der Kontenliste (`/konten`) einzelnen Jobsuchenden seinen eigenen Key freigeben; nach deren Zustimmung laufen ihre Calls über den Key des Admins, solange sie keinen gültigen eigenen haben. Ohne gültigen Key und ohne aktive KI-Freigabe findet für einen Jobsuchenden kein Call statt, seine Treffer bleiben ohne Fehler unbewertet. Meldet Anthropic 401/403, gilt der Key als ungültig, bis er einen neuen hinterlegt; meldet Anthropic aufgebrauchtes Guthaben, gehen über diesen Key eine Stunde lang keine Calls fürs Bewerten mehr raus (Anschreiben und Vorausfüllen fragen trotzdem an, ein gelungener Call hebt die Pause auf; #285). Kein Key steht in einem Log-Eintrag: Das Log ersetzt jedes Muster `sk-ant-…` durch `***`.
- `LLM_MODELL`: Modell für alle LLM-Calls außer Anschreiben (Standard `claude-haiku-5-5`, z. B. `claude-sonnet-5-5` für bessere, aber rund zwanzigmal teurere Bewertungen)
- `LLM_MODELL_ANSCHREIBEN`: Modell nur für Anschreiben-Entwürfe (Standard `claude-sonnet-5-5`, Konzept § 4.11); global wie `LLM_MODELL`
- `LLM_TAGESLIMIT_ANSCHREIBEN`: Standard-Tageslimit nur für Anschreiben-Entwürfe pro Kalendertag und Jobsuchendem (Standard `20`), getrennt von `LLM_TAGESLIMIT`; jeder kann in den Einstellungen einen eigenen Wert setzen. Anschreiben laufen nur mit dem eigenen API-Key, nie über die KI-Freigabe
- `LLM_TAGESLIMIT`: Standard-Tageslimit, höchstens so viele LLM-Calls pro Kalendertag (Europe/Berlin) und Jobsuchendem, alle Zwecke außer Anschreiben zusammen (Standard `300`). Jeder Jobsuchende kann in den Einstellungen einen eigenen Wert setzen (0 = keine Calls); das Limit des einen hält den anderen nicht auf. Ist es erreicht, findet für ihn bis Mitternacht kein Call mehr statt. Es zählt jeder Call, auch wenn die Antwort unbrauchbar war oder gar keine kam (Netz- oder HTTP-Fehler, dann mit 0 Tokens). Zweite Sicherung ist ein Ausgabenlimit, das jeder in seiner Anthropic-Console setzt.
- `LLM_KEY_SCHLUESSEL`: Server-Schlüssel, mit dem die eigenen API-Keys der Jobsuchenden und Lebenslauf, Prioritäten und Musteranschreiben jedes Kandidatenprofils (#152, #215) sowie Dokumente, Ansprechpartner, Anschreiben, das App-Passwort des eigenen Postfachs (#301) und die Bewerbungsadressen, eigene am Treffer und an der Anzeige erkannte (#299), verschlüsselt in der Datenbank stehen (`sodium_crypto_secretbox`, ADR 0006): 32 Byte, base64, nur in `.env.local`. Auf dem Server erzeugt ihn `bin/wizard-server.sh` (auch nachträglich auf einem bestehenden Server, ohne einen vorhandenen zu überschreiben) und zeigt ihn dabei einmal an; lokal z. B. `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`. Leer = in den Einstellungen lässt sich kein API-Key speichern und im Kandidatenprofil weder Lebenslauf noch Prioritäten (auch lokal: ohne Schlüssel in `.env.local` bleibt nur der Wohnort speicherbar), die Seiten sagen es. Der Schlüssel liegt **nicht** im Backup: Er gehört in den Passwortmanager. Geht er verloren oder wird eine Datenbank mit einem anderen Schlüssel wiederhergestellt, gilt jeder gespeicherte Key als „neu eingeben“, und Lebenslauf und Prioritäten lassen sich nicht entschlüsseln: Das Kandidatenprofil zeigt dann einen Hinweis und überschreibt nichts, bis der richtige Schlüssel wieder gesetzt ist. Einen Wechsel des Schlüssels (Rotation) gibt es nicht. Lebensläufe und Prioritäten von vor #152 verschlüsselt die Migration. Ist dabei kein gültiger Schlüssel gesetzt und steht noch etwas im Klartext, bricht sie ab und ändert nichts (auf dem Server scheitert damit das Deployment, lokal `doctrine:migrations:migrate`): Schlüssel setzen und erneut migrieren. Ohne Klartext läuft sie auch ohne Schlüssel durch. Altbestand, der anders in die Datenbank kommt, verschlüsselt `bin/console app:kandidatenprofil:verschluesseln` (`docker compose exec -u www-data app bin/console app:kandidatenprofil:verschluesseln`, auf dem Server in `/opt/jobfinder`; mehrfaches Ausführen schadet nicht, der Befehl nennt die Zahl).
- `LEBENSLAUF_PDF_MAX_GROESSE`: Höchstgröße für den Lebenslauf als PDF (Standard `5M`). PHP und Nginx im Container nehmen höchstens 20 MB an (`docker/php/php.ini`, `docker/nginx/default.conf`); für mehr dort mit anheben.

### Mailversand

Der Jobfinder verschickt Mails (bisher die Bestätigungsmail nach der Registrierung, den Link zum Zurücksetzen des Passworts und die Mail zum Löschantrag mit dem Link „Löschung abbrechen“, Konzept § 4.1). Die Anfrage legt nur den Auftrag als Message in den Transport `async`; die Mail erzeugt und verschickt der Container `worker` über `MAILER_DSN`. Scheitert der Versand, versucht der Worker es dreimal erneut, danach liegt die Message im Failure-Transport (siehe „Worker und Scheduler“).

- `MAILER_DSN`: Zugang zum Mailserver, nur in `.env.local`. Der Platzhalter `null://null` in `.env` verschickt nichts. Solange `MAILER_DSN` den null-Transport nennt, nimmt der Jobfinder keinen Antrag auf „Konto löschen“ an (die Mail mit dem Link „Löschung abbrechen“ käme nie an); die Rückfrage sagt dann, man solle sich an den Admin wenden.
- `MAILER_ABSENDER`: Absender aller Mails, als Adresse oder `Name <Adresse>` (Platzhalter `Jobfinder <jobfinder@example.org>`).
- `DEFAULT_URI`: Adresse, unter der der Jobfinder erreichbar ist. Damit beginnen die Links in den Mails (nicht mit dem Host der Anfrage). `compose.prod.yaml` setzt sie auf `https://<JOBFINDER_DOMAIN>`.

**Lokal** fängt der Mail-Catcher [Mailpit](https://mailpit.axllent.org/) aus `compose.yaml` alle Mails ab: `.env.dev` setzt dafür `MAILER_DSN=smtp://mailpit:1025`, die Mails stehen unter http://localhost:8025. Nichts verlässt den Rechner. `.env.dev` gilt nur mit `APP_ENV=dev` und überschreibt dort `.env.local`; wer lokal einen anderen Mailserver will, trägt ihn in `.env.dev.local` ein.

**Auf dem Server** über ein Postfach im netcup-Webhosting (Konzept § 2, § 4.10; der AVV mit netcup deckt Server und Webhosting). In `/opt/jobfinder/.env.local` eintragen (Rechte 600) und danach `app`, `worker` und `scheduler` neu starten, z. B. mit `bin/deploy.sh <aktueller Tag>` oder `docker compose -f compose.prod.yaml --env-file .env.local up -d`:

```dotenv
MAILER_DSN=smtps://ADRESSE%40DOMAIN:PASSWORT@SERVER:465
MAILER_ABSENDER="Jobfinder <ADRESSE@DOMAIN>"
```

1. Im Webhosting Control Panel (Plesk) bei der Domain eine E-Mail-Adresse mit Mailbox anlegen, das Passwort nur aus Buchstaben und Ziffern (sonst müssen Sonderzeichen in `MAILER_DSN` URL-kodiert werden).
2. Den Postausgangsserver zeigt Plesk neben der Adresse unter „Mail-Clients konfigurieren“ (z. B. `mx9840.netcup.net`, SMTP mit SSL/TLS auf Port 465, daher `smtps://`). In `MAILER_DSN` steht die volle Adresse als Nutzer mit `%40` statt `@`.
3. `MAILER_ABSENDER` nennt dieselbe Adresse. SPF und DKIM trägt netcup für eine Domain im Webhosting selbst ein; einen DMARC-Eintrag (`TXT` bei `_dmarc`, z. B. `v=DMARC1; p=none; rua=mailto:ADRESSE@DOMAIN`) von Hand anlegen, sonst meldet Gmail DMARC als FAIL.
4. Zugang prüfen, ohne den Worker: `docker compose run --rm --no-deps app bin/console mailer:test <empfänger> --from=<ADRESSE@DOMAIN>` (mit `COMPOSE_FILE` und `COMPOSE_ENV_FILES` wie unter „Produktion“). Danach `bin/deploy.sh <laufender Tag>`, damit `app` und `worker` die neuen Werte lesen.
5. Prüfen: als zweites Konto registrieren (Registrierung in den Einstellungen öffnen) und die Bestätigungsmail abwarten, oder „Passwort vergessen“ mit dem eigenen Konto. Kommt keine, zeigt die Statusseite die fehlgeschlagene Message mit der Fehlermeldung des Mailservers.

**netcup sperrt ausgehende Mail-Ports** (25, 465, 587) über die Firewall-Richtlinie „netcup Mail block“ im Server Control Panel. Die Verbindung zum Mailserver läuft dann ohne Fehlermeldung in einen Timeout („Connection timed out“). Abhilfe: im SCP beim Server unter „Firewall“ die Richtlinie „netcup Mail block“ entfernen (auf dem Server am 13.12.2026 erledigt).

Gmail legt eine Kopie jeder verschickten Mail im Ordner „Gesendet“ des Kontos ab; die Datenschutzerklärung nennt das.

Der Server-Wizard fragt diese Werte nicht ab. Ohne eingerichteten Versand kommt keine Bestätigungsmail an, neue Konten lassen sich dann nicht bestätigen; nur das erste Konto einer Instanz (der Admin) gilt ohne Mail als bestätigt. Gmail begrenzt den Versand (für ein normales Konto rund 500 Empfänger pro Tag).

Das Token eines Bestätigungslinks steht nur in der Mail; in der Datenbank steht sein Hash. Die Message an den Worker (`BestaetigungsmailSenden`) trägt nur die ID des Links: Token und Mail entstehen erst im Worker, der die Mail sofort verschickt. In der Tabelle `messenger_messages` steht deshalb nie ein Link, auch nicht im Failure-Transport nach dreimal gescheitertem Versand. Jeder Versuch erzeugt ein neues Token; `messenger:failed:retry` schickt die Mail nach, solange der Link noch gilt (48 Stunden ab der Registrierung).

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

`jobfinder:passwort-zuruecksetzen` ist der Weg des Betreibers, etwa wenn der Mailversand ausfällt. Jobsuchende setzen ihr Passwort selbst zurück: „Passwort vergessen?“ auf der Anmeldeseite schickt einen Link per Mail (1 Stunde gültig, einmal nutzbar; lokal steht die Mail im Mail-Catcher, siehe „Mailversand“), und in den Einstellungen gibt es „Passwort ändern“. Mit einem neuen Passwort enden die bestehenden Sitzungen des Kontos.

Testdaten der BA neu abrufen (braucht Netz, legt anonymisierte Antworten unter `tests/Fixtures/ba/` ab; vor dem Commit von Hand auf Namen durchsehen):

```bash
docker compose exec -u www-data app bin/console app:ba:probe
```

Prüfen, ob sich eine deutschlandweite BA-Abfrage mit mehr als 10.000 Treffern nach den Facetten `befristung` und `berufsfeld` aufteilen lässt (braucht Netz, rund 140 Anfragen, gut zwei Minuten; legt die Antworten unter `tests/Fixtures/ba/aufteilung/` ab, `aufteilung.json` vergleicht die Trefferzahlen; `--was` wählt das Keyword):

```bash
docker compose exec -u www-data app bin/console app:ba:probe-aufteilung
```

Vor dem Commit die Namen in der Facette `arbeitgeber` aller Antworten durch Platzhalter „Arbeitgeber 1“, „Arbeitgeber 2“ … ersetzen und `firma` auf Personennamen durchsehen. Die Facette zählt tausende Firmen, viele mit Inhabernamen, die die automatische Anonymisierung nicht erkennt; `BaFixturesTest` schlägt fehl, solange dort echte Namen stehen.

Regulären BA-Lauf sofort starten (sonst alle 4 Stunden über den Scheduler, `BA_LAUF_INTERVALL`, im festen Takt ab 00:30 Uhr; ein Lauf von Hand verschiebt den Takt nicht). Ohne Option übernimmt der Worker, mit `--sofort` läuft alles im Befehl und er zeigt pro Abfrage die Zahlen und die Gesamtzahl der Stellen; nur das Bewerten der neuen Treffer übernimmt auch dann der Worker:

```bash
docker compose exec -u www-data app bin/console app:ba:lauf
docker compose exec -u www-data app bin/console app:ba:lauf --sofort
```

Voll-Abgleich der BA sofort starten (sonst wöchentlich über den Scheduler, `BA_VOLL_ABGLEICH_ZEITPLAN`): jede Abfrage ohne Datumsgrenze; Anzeigen, die eine vollständig abgeglichene Abfrage nicht mehr liefert, werden als verschwunden markiert. Abfragen mit mehr als 10.000 Treffern werden dafür in Teilabfragen zerlegt. Nach einem vollständigen Voll-Abgleich verschwinden außerdem die BA-Anzeigen, deren Abfragen alle nicht mehr laufen (Suchprofil gelöscht, geändert oder deaktiviert). `--sofort` zeigt zusätzlich, wie viele Anzeigen verschwunden sind und wie viele Teilabfragen es gab, und getrennt davon „Verschwunden, Abfrage läuft nicht mehr“:

```bash
docker compose exec -u www-data app bin/console app:ba:voll-abgleich
docker compose exec -u www-data app bin/console app:ba:voll-abgleich --sofort
```

Stellen neu sichten: alle noch ausgeschriebenen Stellen plus alle Treffer ab „Interessant“ gegen die aktiven Suchprofile prüfen. Automatisch passiert das im Worker nach Änderungen an Suchprofil oder Wohnort; nach dem Zuordnen eines BA-Laufs werden die angelegten oder geänderten Stellen gesichtet (bei `--sofort` im Befehl, Zeile „Gesichtet: …“). Ohne Option für alle Jobsuchenden, mit `--email` für einen; die Tabelle zeigt pro Jobsuchendem die Zahl der Sichtungen, neuen Treffer und zurückgefallenen Treffer:

```bash
docker compose exec -u www-data app bin/console app:sichten
docker compose exec -u www-data app bin/console app:sichten --email=du@example.org
```

LLM-Anbindung prüfen: schickt eine kurze Testanfrage (Prompt `prompts/probe.md`) und zeigt Modell, Antwort sowie Input- und Output-Tokens. `--email` ist Pflicht: Der Call geht mit dem API-Key dieses Jobsuchenden raus, zählt für sein Tageslimit und steht als „Testanfrage“ in seinen Einstellungen (Übersicht zum eigenen Konto) und in den Summen der Statusseite. Ohne `--email` oder ohne gültigen Key bricht der Befehl mit einem Hinweis ab:

```bash
docker compose exec -u www-data app bin/console app:llm:probe --email=du@example.org
```

Treffer bewerten: bewertet die Treffer ohne Bewertung des Jobsuchenden aus `--email` (Pflicht, ein Bewerten für alle auf einmal gibt es nicht) gegen sein Kandidatenprofil (Prompt `prompts/bewertung.md`, ein LLM-Call pro Treffer, mit seinem API-Key und seinem Tageslimit), älteste zuerst, nicht bei „Verworfen“ und „Absage“, auch Treffer von vor dem Hinterlegen des Keys. Ohne `--email` oder ohne gültigen Key bricht der Befehl mit einem Hinweis ab; ohne Kandidatenprofil oder mit leerem Lebenslauf wird nicht bewertet. Am Ende stehen die Zahl der Bewertungen, Fehler (z. B. eine ungültige Antwort, Einzelheiten im Log) und die verbrauchten Tokens; ist das Tageslimit erreicht, das Guthaben aufgebraucht oder weist Anthropic den Key ab, hört der Befehl mit einem Hinweis auf. `--sichtung` nimmt nur einen Treffer (die ID steht in der URL der Detailansicht), `--anzahl` begrenzt die Zahl, `--zeigen` gibt Score, Datengrundlage, Begründung und Pro/Contra der neuen Bewertungen als Tabelle aus:

```bash
docker compose exec -u www-data app bin/console app:bewerten --email=du@example.org --anzahl=10 --zeigen
```

Automatisch geht jeder neue Treffer ohne Bewertung (nach dem Sichten, beim neuen Sichten, nach „trotzdem aufnehmen“) als eigene Message an den Worker, und der Scheduler holt stündlich Treffer ohne Bewertung nach, älteste zuerst, solange das Tageslimit des Jobsuchenden reicht; jeder Treffer ist dabei ein eigener Schritt, ein Treffer ohne Bewertung hält die übrigen nicht auf. Automatisch bewertet und nachgeholt werden nur Treffer von Jobsuchenden mit gültigem API-Key, die nach dem Hinterlegen des Keys entstanden sind. Die Messages tragen nur IDs, nie den Key. Ohne gültigen Key, bei erreichtem Tageslimit oder aufgebrauchtem Guthaben bleiben Treffer ohne Fehler unbewertet. Ein vorübergehender Fehler des Anbieters (keine Verbindung, Ratenlimit, Serverfehler) wird wiederholt (3×, danach Failure-Transport), eine ungültige Antwort nicht; beides holt spätestens der nächste stündliche Lauf nach.

Tagesmail als Vorschau (#259, Konzept § 4.8): schickt dem Jobsuchenden aus `--email` (Pflicht) die Tagesmail mit seinen neuen Treffern an die Adresse seines Kontos, so wie sie regelmäßig kommt (die regelmäßige Tagesmail schaltet jeder in den Einstellungen selbst ein, #260): Treffer im Stand Neu, noch ausgeschrieben, ab dem Mindest-Score des Kontos (Standard 70, #261; ohne Score nur, wenn sie nicht auf eine Bewertung warten), höchstens 15 einzeln und der Rest als Zahl. Standard sind die Treffer der letzten 24 Stunden, `--seit` nimmt sie ab 00:00 eines Tages. Die Mail geht sofort über `MAILER_DSN` (lokal in den Mail-Catcher), der Befehl ändert nichts in der Datenbank. Gibt es nichts Neues, sagt er das und schickt nichts:

```bash
docker compose exec -u www-data app bin/console app:tagesmail:vorschau --email=du@example.org
docker compose exec -u www-data app bin/console app:tagesmail:vorschau --email=du@example.org --seit=2026-12-20
```

### Front-End-Abhängigkeiten

Turbo und Stimulus kommen über die Importmap (`importmap.php`). Die heruntergeladenen Dateien liegen eingecheckt unter `assets/vendor/` (samt `installed.php`), damit CI, Docker-Build und Container-Start nicht von `cdn.jsdelivr.net` abhängen (#183); `importmap:install` in den auto-scripts von Composer findet sie dort und lädt nichts. Die CI sperrt `cdn.jsdelivr.net` und fällt damit auf, wenn doch etwas fehlt. Aktualisieren oder hinzufügen (braucht Netz zu jsDelivr), dann `importmap.php` und `assets/vendor/` zusammen committen:

```bash
docker compose exec -u www-data app bin/console importmap:outdated
docker compose exec -u www-data app bin/console importmap:update @hotwired/turbo
docker compose exec -u www-data app bin/console importmap:require <paket>
```

Herkunft der eingecheckten Dateien: byte-gleich mit dem, was `importmap:install` im CI-Run [49038712342](https://github.com/Sproxs/jobfinder/actions/runs/49038712342) frisch von jsDelivr geladen hat (Job „PHPUnit (parallel)“, damals noch ohne eingechecktes `assets/vendor/`). SHA-256 dieses Stands:

```
60699fbeea3870b7c8af1bc70fd341407a56667999d1298fb1c96d0971c15502  assets/vendor/@hotwired/turbo/turbo.index.js
73edeb2da02d53524d4cf8557854bfc6276c4aed7f22867d0a5bec872bb64e3a  assets/vendor/@hotwired/stimulus/stimulus.index.js
8cfae3191329a1b0ec36025bba162b37cf5b48c616dbb462c40dd389e4bfb059  assets/vendor/installed.php
```

Nach einem Update `sha256sum` der neuen Dateien hier eintragen. Prüfen: `sha256sum assets/vendor/@hotwired/*/*.js assets/vendor/installed.php`; gegen das CDN vergleichen geht nur mit Netz zu jsDelivr: `assets/vendor/` in einer Kopie des Projekts löschen, dort `importmap:install` ausführen und mit `diff -r` gegen das eingecheckte `assets/vendor/` vergleichen (so ist der Beleg oben entstanden).

## Erster Start

Nach `doctrine:migrations:migrate` unter http://localhost:8080/registrieren registrieren. Worker und Scheduler legen danach von selbst los. Der erste Nutzer wird Admin und gilt ohne Bestätigungsmail als bestätigt, danach ist die Registrierung zu. Öffnen und schließen lässt sie sich unter „Einstellungen“. Jedes weitere Konto ist erst aktiv, nachdem der Link aus der Bestätigungsmail geöffnet und dort der Knopf „E-Mail-Adresse bestätigen“ gedrückt wurde (48 Stunden gültig; der Abruf des Links allein bestätigt nichts); lokal steht die Mail im Mail-Catcher unter http://localhost:8025 (siehe „Mailversand“). Nie bestätigte Konten löscht der Scheduler täglich, sobald 7 Tage seit der Registrierung um sind und kein Bestätigungslink mehr gültig ist.

## Worker und Scheduler

Alle Pipeline-Schritte laufen als Messages über den Doctrine-Transport `async` (Tabelle `messenger_messages`). Der Scheduler schickt alle 5 Minuten einen Heartbeat an den Worker, alle 4 Stunden einen regulären BA-Lauf (00:30, 04:30, 08:30 …, in der Sommerzeit eine Stunde später), samstags um 3 Uhr den BA-Voll-Abgleich, stündlich das Nachholen fehlender Bewertungen, stündlich das Löschen abgelaufener Sessions, stündlich zur vollen Stunde die Prüfung der Tagesmail (ab der gewählten Stunde, Standard 7 Uhr, bekommt jedes Konto mit eingeschalteter Tagesmail an seinen gewählten Wochentagen einmal am Tag einen Durchlauf als eigene Message; #260, #261) und einmal am Tag das endgültige Löschen der Konten, deren Löschfrist von 7 Tagen abgelaufen ist („Konto löschen“ in den Einstellungen); den Zeitpunkt zeigt die Statusseite (http://localhost:8080/status), zusammen mit den letzten Quellenläufen aller Abfragen, der Zahl der fehlgeschlagenen Messages und dem LLM-Verbrauch aller Jobsuchenden als Summen (Calls und Tokens heute und in den letzten 30 Tagen je Zweck und Modell der Calls, dazu das eingestellte Modell). Oben auf der Statusseite steht die Auslastung als Ampel: gelb, wenn die älteste wartende Message länger als 15 Minuten wartet, der letzte reguläre BA-Lauf länger als der halbe Takt gedauert hat (oder ein laufender schon so lange läuft) oder weniger als 5 GB auf dem Volume mit den Backups frei sind; rot ab 60 Minuten, dem ganzen Takt, weniger als 2 GB oder bei überfälligem Heartbeat (Schwellen in `src/Service/Status/Auslastungsampel.php`). Darunter stehen die Einzelheiten: wartende Messages je Transport mit dem Alter der ältesten, getrennt davon die Messages, die der Worker gerade verarbeitet („in Arbeit“ mit der Dauer, kein Stau), und die Messages, die absichtlich bis zu einem späteren Zeitpunkt warten (z. B. am Tageslimit bis 00:00, kein Stau), die Laufzeit des letzten regulären BA-Laufs im Vergleich zum Takt und des letzten Voll-Abgleichs, die Zahl der Jobsuchenden, aktiven Suchprofile, BA-Abfragen pro Lauf und Stellen mit aktiver Anzeige, der freie Speicherplatz des Volumes mit den Backups und die Größe der Datenbank. Die Statusseite sehen nur Admins, auch den Link in der Navigation; alle anderen bekommen dort 403. Jeder Jobsuchende sieht stattdessen in den Einstellungen die Übersicht zu seinem Konto: Zustand des API-Keys, eigenes Tageslimit und eigene Calls heute, eigene Calls und Tokens je Zweck und die letzten 20 Quellenläufe der Abfragen aus seinen aktiven Suchprofilen.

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

Der Scheduler sichert die Datenbank einmal pro Woche (Standard Sonntag 03:00, `BACKUP_ZEITPLAN`) mit `pg_dump` im komprimierten Custom-Format nach `/backups/jobfinder-<Datum>-<Uhrzeit>.dump` (Volume `backups`). Die letzten 4 Dumps bleiben, ältere löscht das nächste erfolgreiche Backup. Ein fehlgeschlagenes Backup löscht nichts. Die Tabelle `sessions` kommt nur leer in den Dump (wie beim Dump vor dem Deploy): Session-IDs sind gültige Anmeldungen und gehören in kein Backup. Die Statusseite zeigt das letzte Backup und warnt, wenn es fehlgeschlagen oder älter als 8 Tage ist.

Die Dumps liegen auf demselben Rechner wie die Datenbank. Sie helfen gegen Fehlbedienung, nicht gegen einen Plattenschaden. Deshalb gehen sie zusätzlich verschlüsselt nach Google Drive, sobald das eingerichtet ist (siehe „Backups in Google Drive“).

Sofort sichern (z. B. vor einem Update):

```bash
docker compose exec -u www-data app bin/console app:backup
```

Vorhandene Backups ansehen:

```bash
docker compose exec -u www-data app bin/console app:backup:wiederherstellen
```

Wiederherstellen ersetzt den **gesamten** Inhalt der Datenbank durch den Stand des Backups. Alles, was danach dazukam, ist weg, auch die Protokolle dieses und späterer Backups auf der Statusseite (die Dateien selbst bleiben). Alle Jobsuchenden sind danach abgemeldet, weil das Backup keine Sessions enthält:

```bash
docker compose stop worker scheduler
docker compose exec -u www-data app bin/console app:backup:wiederherstellen jobfinder-2026-11-29-030000.dump
docker compose exec -u www-data app bin/console doctrine:migrations:migrate
docker compose start worker scheduler
```

Der Befehl fragt vorher nach (ohne Rückfrage: `--force`). Er entfernt zuerst im Schema `public` auch, was nicht im Backup steht (etwa Tabellen aus Migrationen, die jünger sind als das Backup): Tabellen (auch partitionierte), Sichten (auch materialisierte), Sequenzen, Funktionen, Prozeduren, Aggregate, Typen (Enum, Domain, Range, Composite, Shell-Typ), Collations, Konvertierungen, Operatoren samt Klassen und Familien und die Objekte der Volltextsuche, dazu eigene Schemas und Erweiterungen (Fremdtabellen und eigene Basistypen sind im Entfernen vorgesehen, aber nicht per Test geprüft). Danach spielt er den Dump ein. Beides geschieht in einer Transaktion: Scheitert sie, auch an einer beschädigten Datei, bleibt die Datenbank, wie sie war. Die Meldung nennt dann nur die Fehlerzeile von PostgreSQL, ohne das SQL und ohne die Zeile aus den Daten, an der es scheiterte; die Fehlerzeile selbst kann bei manchen Fehlern einen einzelnen Wert enthalten. Danach entspricht alles in den Schemas der Datenbank samt `doctrine_migration_versions` genau dem Backup, und `doctrine:migrations:migrate` bringt ein älteres Backup auf den Stand des Codes. Das SQL des Dumps geht dabei direkt von `pg_restore` an `psql`; eine Zwischendatei entsteht nicht. Statt eines Namens aus `/backups` geht auch ein Pfad zu einer Dump-Datei im Container.

Eine Grenze hat das Entfernen: Was in keinem Schema liegt (Event-Trigger, Publikationen, Subskriptionen, Foreign-Data-Wrapper und ihre Server, Sprachen, Casts, Transformationen, Zugriffsmethoden und Large Objects), ersetzt der Befehl nur, wenn es im Backup steht. Ist so ein Objekt erst nach dem Backup entstanden, bleibt es stehen, sofern es nicht zu einer Erweiterung gehört oder an einem entfernten Objekt hängt. Eine Migration, die es anlegt, scheitert nach dem Wiederherstellen eines älteren Backups dann an „already exists“; in dem Fall das Objekt vorher von Hand entfernen (`DROP …`, bei Large Objects `lo_unlink`). Derzeit legt keine Migration so etwas an.

Einen Dump vom Host holen oder dorthin kopieren:

```bash
docker compose cp app:/backups/jobfinder-2026-11-29-030000.dump .
docker compose cp jobfinder-2026-11-29-030000.dump app:/backups/
```

### Backups in Google Drive

Nach jedem erfolgreichen Backup (wöchentlich und `app:backup`) spiegelt rclone die Dumps in einen eigenen Ordner in Google Drive. Inhalt und Dateinamen sind dort mit rclone crypt verschlüsselt, Google sieht nur Zeichensalat. In Drive bleiben wie lokal die letzten 4; neue Dumps kommen dazu, ältere löscht erst das Spiegeln danach. Hochgeladen werden nur die wöchentlichen Dumps (`jobfinder-<Datum>-<Uhrzeit>.dump`), andere Dateien in `/backups` nicht. Ein fehlgeschlagener Upload löscht nichts, weder lokal noch in Drive; er steht rot auf der Statusseite mit dem Zeitpunkt des letzten erfolgreichen Uploads, und `app:backup` endet dann mit Fehlercode. rclone steckt in fester Version im Image (`RCLONE_VERSION` im `Dockerfile`).

Eingerichtet wird es über sechs Werte in `.env.local`; sind alle leer, wird nichts hochgeladen und die Statusseite zeigt „Google Drive nicht eingerichtet“. Ist nur ein Teil gesetzt, scheitert der Upload mit einem Hinweis auf den fehlenden Wert.

| Variable | Bedeutung |
|---|---|
| `BACKUP_DRIVE_ORDNER` | Ordner als rclone-Pfad, z. B. `gdrive:jobfinder-backups`; `gdrive:` ist das Google Drive aus `BACKUP_DRIVE_TOKEN` |
| `BACKUP_DRIVE_TOKEN` | OAuth-Token von rclone für das Google-Konto (JSON, in einfachen Anführungszeichen). rclone darf nur auf Dateien zugreifen, die es selbst angelegt hat (`drive.file`) |
| `BACKUP_DRIVE_CLIENT_ID`, `BACKUP_DRIVE_CLIENT_SECRET` | eigener OAuth-Client (Typ „Desktop-App“) in einem eigenen Google-Cloud-Projekt, mit dem das Token ausgestellt wurde; nur für `gdrive:` nötig |
| `BACKUP_DRIVE_PASSWORT`, `BACKUP_DRIVE_SALT` | Passwort und Salt von rclone crypt im Klartext |

Alle sechs Werte erzeugt der Wizard auf dem eigenen Rechner (mit Browser, nicht auf dem Server). Er braucht rclone und openssl, führt durch das Anlegen des eigenen OAuth-Clients in Google Cloud, meldet damit bei Google an, legt den Ordner an, erzeugt Passwort und Salt, wartet, bis beide im Passwortmanager stehen, macht einen Probelauf und gibt die Zeilen für `.env.local` aus:

```bash
bin/wizard-drive.sh
```

**Warum ein eigener OAuth-Client:** Ohne eigene Client-ID nimmt rclone seinen eingebauten Client, den sich alle rclone-Nutzer teilen. Google lehnt Anmeldungen darüber oft mit `Error 403: rate_limit_exceeded` ab, und rclone schaltet ihn 2026 ab ([Ankündigung](https://forum.rclone.org/t/google-drive-and-google-photos-users-action-required/54005)). Der Wizard führt deshalb einmalig durch Projekt, Drive API, Zustimmungsbildschirm und Client in der Google Cloud Console. Wichtig: Die App muss unter „Zielgruppe“ auf **„In Produktion“** stehen. Im Status „Testing“ läuft das Token nach 7 Tagen ab, und die Uploads scheitern (rot auf der Statusseite). Eine Prüfung durch Google braucht es nicht, weil der Scope `drive.file` nicht sensibel ist. Ist „App veröffentlichen“ ausgegraut, unter „Branding“ Startseite und Datenschutzerklärung eintragen. Wer Client-ID oder Secret wechselt, muss sich neu anmelden; der Wizard verwirft dann das alte Token.

Die Werte landen in `var/wizard-drive.env` (nur für dich lesbar), nicht in der `.env.local` des Projektordners: Sonst würde auch die lokale Entwicklung nach Drive hochladen. Auf dem Server die sechs Zeilen in `.env.local` eintragen, dann `docker compose up -d` (übernimmt sie in `app`, `worker` und `scheduler`) und mit `app:backup` prüfen.

**Passwort und Salt** stehen nur in `.env.local` auf dem Server und im Passwortmanager. Ohne sie sind die Backups in Drive unbrauchbar. Nachträglich ändern macht die vorhandenen Backups unlesbar; sie bleiben dann in Drive liegen und werden nicht mehr aufgeräumt.

#### Ein Backup aus Google Drive zurückholen

Auf dem Server (oder einem neuen, mit derselben `.env.local`; nach einem Totalausfall die sechs `BACKUP_DRIVE_*`-Werte aus dem Passwortmanager bzw. aus einem neuen Lauf des Wizards mit demselben Passwort und Salt):

```bash
# Backups in Drive ansehen, neueste zuerst
docker compose exec -u www-data app bin/console app:backup:aus-drive
# entschlüsselt nach /backups holen
docker compose exec -u www-data app bin/console app:backup:aus-drive jobfinder-2026-11-29-030000.dump
# einspielen wie oben
docker compose stop worker scheduler
docker compose exec -u www-data app bin/console app:backup:wiederherstellen jobfinder-2026-11-29-030000.dump
docker compose exec -u www-data app bin/console doctrine:migrations:migrate
docker compose start worker scheduler
```

Die CI spielt genau diesen Weg bei jedem PR durch, mit einem crypt-Remote über einem Verzeichnis im Container statt Google Drive (Schritt „Backup nach Google Drive und zurück“ in `.github/workflows/ci.yml`).

Ohne Server, nur mit rclone auf dem eigenen Rechner: `rclone config` → neues Remote `gdrive` (Typ `drive`, `client_id` und `client_secret` aus `BACKUP_DRIVE_CLIENT_ID` und `BACKUP_DRIVE_CLIENT_SECRET`, Scope `drive.file`, im Browser anmelden), dann ein zweites Remote `jobfindercrypt` (Typ `crypt`, Remote `gdrive:jobfinder-backups`, Dateinamen `standard`, Verzeichnisnamen verschlüsseln `true`, als Passwort `BACKUP_DRIVE_PASSWORT` und als zweites Passwort (Salt) `BACKUP_DRIVE_SALT` jeweils selbst eingeben). Danach `rclone ls jobfindercrypt:` und `rclone copy jobfindercrypt:jobfinder-2026-11-29-030000.dump .`. Der Dump lässt sich mit `pg_restore` in jede PostgreSQL-18-Datenbank einspielen.

## Produktion

Auf dem Server läuft statt des Dev-Setups das fertige Produktions-Image (Stufe `prod` im `Dockerfile`): Code, Abhängigkeiten ohne Dev-Pakete und kompilierte Assets stecken im Image, `APP_ENV=prod`, kein eingebundener Projektordner, kein `composer install` beim Start. Es baut auf `debian:trixie-slim` auf und enthält keinen Compiler: PHP samt Erweiterungen kommt fertig gebaut aus der Stufe `base` (offizielles PHP-Image), dazu nur die Laufzeit-Bibliotheken; fehlt eine davon oder lädt ein Modul nicht, bricht schon der Build ab. Die CI baut es bei jedem PR und Push und legt es nach jedem Push auf `main` mit grüner CI in der GitHub Container Registry ab:

- `ghcr.io/sproxs/jobfinder:sha-<kurzer SHA>`: ein Tag pro Commit auf `main`
- `ghcr.io/sproxs/jobfinder:main`: immer der neueste Stand von `main`

Das Paket ist privat wie das Repo. Zum Ziehen meldet sich der Server einmal mit einem Token an, das `read:packages` darf: `docker login ghcr.io -u <github-name>`. Einen neuen Server richtet der Wizard samt dieser Anmeldung ein (siehe „Server einrichten“).

`compose.prod.yaml` startet:

| Container | Inhalt |
|---|---|
| `caddy` | Reverse-Proxy, holt und erneuert das Zertifikat von Let's Encrypt für `JOBFINDER_DOMAIN`, leitet http auf https um. Einziger Container mit veröffentlichten Ports (80, 443) |
| `web` | Nginx aus dem Produktions-Image: liefert die kompilierten Assets aus und reicht PHP-Anfragen an `app` weiter. Bekommt keine Secrets und kein Volume |
| `app` | php-fpm aus dem Produktions-Image |
| `worker`, `scheduler` | wie im Dev-Setup, aus demselben Image |
| `db` | PostgreSQL 18 |

Volumes: `db_data` (Datenbank), `backups` (Dumps), `caddy_data` und `caddy_config` (Zertifikate). Die Docker-Logs aller Container werden rotiert (je höchstens 3 Dateien à 10 MB).

Auf dem Server liegen nur `compose.prod.yaml` und `.env.local` nebeneinander. `.env.local` enthält alle Werte und Secrets, gehört dem Betreiber und hat die Rechte 600 (`chmod 600 .env.local`). Im Image stecken keine Secrets, dort steht nur `.env` mit Platzhaltern.

```dotenv
# Pflicht
JOBFINDER_DOMAIN=jobfinder.example.org
# Optional: frühere Domains, durch Leerzeichen getrennt, leiten dauerhaft auf JOBFINDER_DOMAIN um
JOBFINDER_WEITERLEITUNG_VON=jobfinder-mk.de
APP_SECRET=<openssl rand -hex 32>
# Nur Buchstaben und Ziffern, es steht unverändert in der Datenbank-URL
POSTGRES_PASSWORD=<openssl rand -hex 32>
# Dringend empfohlen: Setup-Token für die erste Registrierung und Ping-URL für healthchecks.io
REGISTRIERUNG_SETUP_TOKEN=<openssl rand -hex 24>
HEARTBEAT_PING_URL=https://hc-ping.com/<check-id>
# Verantwortlicher auf der öffentlichen Seite /datenschutz
DATENSCHUTZ_NAME="<Vor- und Nachname>"
DATENSCHUTZ_ANSCHRIFT="<Straße Nr., PLZ Ort>"
DATENSCHUTZ_EMAIL=<Kontaktadresse>
# LLM: Die API-Keys hinterlegt jeder Jobsuchende selbst in den Einstellungen; LLM_MODELL und LLM_TAGESLIMIT nur bei Bedarf
# Server-Schlüssel für die eigenen API-Keys der Jobsuchenden (ADR 0006); auch im Passwortmanager sichern
LLM_KEY_SCHLUESSEL=<head -c 32 /dev/urandom | base64>

# Welcher Stand läuft (Standard: main); setzt bin/deploy.sh bei jedem Deployment
# JOBFINDER_IMAGE_TAG=sha-<kurzer SHA>
NOMINATIM_USER_AGENT="Jobfinder/0.1 (+https://github.com/Sproxs/jobfinder; du@example.org)"
```

| Variable | Bedeutung |
|---|---|
| `JOBFINDER_DOMAIN` | Domain, unter der der Jobfinder erreichbar ist; der DNS-Eintrag muss auf den Server zeigen, sonst bekommt Caddy kein Zertifikat |
| `JOBFINDER_WEITERLEITUNG_VON` | optional: frühere Domains, durch Leerzeichen getrennt. Caddy holt auch für sie ein Zertifikat und leitet jede Anfrage samt Pfad und Query dauerhaft (301) auf dieselbe Adresse unter `JOBFINDER_DOMAIN` um. Ihr DNS-Eintrag muss weiter auf den Server zeigen. Nach einer Änderung (auch an `JOBFINDER_DOMAIN`) `docker compose up -d --force-recreate caddy`, denn `deploy.sh` legt `caddy` nur bei geändertem Caddyfile neu an |
| `APP_SECRET` | Symfony-Secret (Sessions, CSRF) |
| `POSTGRES_PASSWORD` | Passwort der Datenbank; `POSTGRES_USER` und `POSTGRES_DB` sind optional (Standard `jobfinder`) |
| `JOBFINDER_IMAGE`, `JOBFINDER_IMAGE_TAG` | welches Image läuft (Standard `ghcr.io/sproxs/jobfinder:main`); den Tag schreibt `deploy.sh` (siehe „Deployment“), die Statusseite zeigt ihn samt Commit |
| `JOBFINDER_CADDYFILE_STAND` | schreibt `deploy.sh`, nicht von Hand setzen: Hash des Caddyfiles in `compose.prod.yaml`, steht als Label an `caddy`. Ändert er sich, legt der Deploy `caddy` neu an (siehe „Deployment“) |
| `CADDY_GLOBAL_OPTIONS` | optionale globale Caddy-Optionen, z. B. `email du@example.org` für Hinweise von Let's Encrypt oder `local_certs` für eine interne CA statt Let's Encrypt (CI) |
| `REGISTRIERUNG_SETUP_TOKEN`, `HEARTBEAT_PING_URL` | Setup-Token für die erste Registrierung und Ping-URL des Heartbeats, siehe „Konfiguration“; beides Secrets |
| `DATENSCHUTZ_NAME`, `DATENSCHUTZ_ANSCHRIFT`, `DATENSCHUTZ_EMAIL` | Verantwortlicher auf der Seite `/datenschutz`, siehe „Konfiguration“; keine Secrets, aber personenbezogen und deshalb nicht im Repo |
| `LLM_MODELL`, `LLM_TAGESLIMIT`, `LLM_MODELL_ANSCHREIBEN`, `LLM_TAGESLIMIT_ANSCHREIBEN` | LLM für Bewertung und Anschreiben (Modelle und Standard-Tageslimits), siehe „Konfiguration“; die API-Keys hinterlegt jeder Jobsuchende selbst; ohne Eintrag gelten die Standards aus `.env` |
| `LLM_KEY_SCHLUESSEL` | Server-Schlüssel für die verschlüsselt gespeicherten API-Keys, Lebensläufe, Prioritäten und Musteranschreiben der Jobsuchenden sowie Dokumente, Ansprechpartner, Anschreiben und App-Passwörter der eigenen Postfächer, siehe „Konfiguration“; ein Secret, das nicht im Backup liegt |
| `BACKUP_DRIVE_ORDNER`, `BACKUP_DRIVE_TOKEN`, `BACKUP_DRIVE_CLIENT_ID`, `BACKUP_DRIVE_CLIENT_SECRET`, `BACKUP_DRIVE_PASSWORT`, `BACKUP_DRIVE_SALT` | verschlüsselte Backups in Google Drive, siehe „Backups in Google Drive“; Token, Client-Secret, Passwort und Salt sind Secrets |
| alle Einstellungen aus `.env` | z. B. `NOMINATIM_USER_AGENT`, `MAILER_DSN`, `BACKUP_ZEITPLAN`; ohne Eintrag gilt der Platzhalter aus `.env` |

`DATABASE_URL`, `DEFAULT_URI` und `TRUSTED_PROXIES` setzt `compose.prod.yaml` selbst; Einträge dafür in `.env.local` gelten nicht. Der Drive-Zugang für Backups (`BACKUP_DRIVE_*`, erzeugt von `bin/wizard-drive.sh`) steht ebenfalls in `.env.local`, siehe „Backups in Google Drive“.

Docker Compose braucht beide Dateien bei jedem Befehl. Am einfachsten einmal pro Shell setzen:

```bash
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local
docker compose pull
docker compose up -d
docker compose exec -u www-data app bin/console doctrine:migrations:migrate --no-interaction
```

`worker` und `scheduler` warten, bis die Datenbank migriert ist. Konsolenbefehle laufen auch hier als `www-data` (sonst gehören neue Cache-Dateien root), die Befehle aus „Konsolenbefehle im Container“ und „Backups“ gelten unverändert. Logs: `docker compose logs -f app web worker scheduler caddy`.

Das Produktions-Image lokal ausprobieren: `compose.prod.yaml` und ein eigenes `.env.local` in einen leeren Ordner legen (das `.env.local` im Projektordner gehört dem Dev-Setup) und dort starten. Für `localhost` nimmt Caddy von selbst eine interne CA, der Browser warnt also. Der Projektname `jobfinder-prod` trennt Container und Volumes vom Dev-Setup, das ebenfalls `jobfinder` heißt; die Ports 80 und 443 müssen frei sein.

```bash
docker build --target prod -t jobfinder:lokal .
# im leeren Ordner, .env.local mit: JOBFINDER_DOMAIN=localhost, JOBFINDER_IMAGE=jobfinder, JOBFINDER_IMAGE_TAG=lokal, APP_SECRET, POSTGRES_PASSWORD
docker compose -p jobfinder-prod -f compose.prod.yaml --env-file .env.local up -d
```

## Server einrichten

Einen frischen Debian-13-VPS (Konzept § 4.10) richtet der Wizard `bin/wizard-server.sh` ein und startet dort den Jobfinder zum ersten Mal. Er läuft auf deinem Rechner (Linux, macOS, WSL oder Git Bash) aus dem Projektordner und verbindet sich per SSH:

```bash
bin/wizard-server.sh
```

Vorher: VPS mit Debian 13 und deinem SSH-Key (#70) und ein DNS-Eintrag der Domain auf die IPv4 des Servers (#71). Ohne hinterlegten Key fragt der Wizard einmal nach dem root-Passwort und trägt den Key damit ein.

Der Wizard führt in elf Stages durch diese Teile und sagt bei jedem, was er tut:

1. Voraussetzungen (`ssh`, `ssh-keygen`, `curl`) und SSH-Key auf deinem Rechner, Adresse des Servers
2. **Grundeinrichtung:** Nutzer `deploy` mit sudo (ohne Passwort, Anmeldung nur per Key), 2 GB Swap, Zeitzone Europe/Berlin, automatische Sicherheitsupdates (`unattended-upgrades`), Docker Engine mit Compose-Plugin aus dem Repository von Docker, Firewall (`ufw`) eingehend nur für 22, 80 und 443
3. **SSH absichern:** kein root-Login, keine Passwörter (`/etc/ssh/sshd_config.d/10-jobfinder.conf`); erst nachdem die Anmeldung als `deploy` geklappt hat, und nur nach Rückfrage
4. **`/opt/jobfinder`** mit `compose.prod.yaml` und `deploy.sh` aus dem Projektordner und `.env.local` (Rechte 600, gehört `deploy`). `APP_SECRET`, `POSTGRES_PASSWORD`, `REGISTRIERUNG_SETUP_TOKEN` und `LLM_KEY_SCHLUESSEL` entstehen auf dem Server; fehlt einer auf einem bestehenden Server, ergänzt der Wizard ihn, vorhandene bleiben. Einen neu erzeugten `LLM_KEY_SCHLUESSEL` zeigt der Wizard genau einmal an, mit dem Hinweis, ihn im Passwortmanager zu sichern (er liegt nicht im Backup). Der Wizard fragt nach der Domain, optional nach der Ping-URL von healthchecks.io (nur `https://hc-ping.com/<check-id>` oder `…/<ping-key>/<slug>`; ist sie ungültig, etwa doppelt eingefügt, fragt er erneut) und übernimmt die Drive-Werte aus `var/wizard-drive.env`, falls es sie gibt
5. **Anmeldung bei ghcr.io** mit einem Token (classic), das nur `read:packages` darf; es geht direkt an `docker login` auf dem Server
6. **Erster Start:** Image ziehen, alle Dienste starten, migrieren und `https://<domain>/anmelden` prüfen
7. **Automatisches Deployment:** erzeugt den Deploy-Key `var/deploy-key` (ed25519, ohne Passphrase), trägt ihn für `deploy` ein, prüft die Anmeldung damit und nennt die drei GitHub-Secrets mit ihren Werten (setzt sie auf Wunsch mit `gh`), siehe „Deployment“. Danach zeigt er das Setup-Token für die erste Registrierung

Jeder Schritt prüft erst, ob er schon erledigt ist. Abbrechen und neu starten geht jederzeit, ein zweiter Lauf ändert nichts und erzeugt keine neuen Secrets. So lassen sich Ping-URL oder Drive-Werte auch später nachtragen: Wizard erneut ausführen. Auf deinem Rechner speichert er Nichtgeheimes (Adresse, Domain, Pfad des Keys, GitHub-Name) in `var/wizard-server.env` und den Deploy-Key in `var/deploy-key` (nur für dich lesbar); den Key darfst du löschen, sobald er als GitHub-Secret gespeichert ist, ein neuer Lauf erzeugt dann einen neuen.

Die Arbeit auf dem Server macht `bin/server-einrichten.sh`; der Wizard kopiert es nach `~/server-einrichten.sh` und ruft es Schritt für Schritt auf. Von Hand geht das auch, z. B. `sudo bash server-einrichten.sh app-verzeichnis`. Ohne Argument zeigt es alle Schritte. Die CI prüft beide Skripte mit ShellCheck und spielt die Schritte ohne systemd in einem frischen Debian-13-Container durch (`.github/ci/server-einrichten-test.sh`).

Gut zu wissen:

- Docker veröffentlicht Ports an `ufw` vorbei. Das ist unkritisch, solange wie in `compose.prod.yaml` nur Caddy Ports veröffentlicht (80, 443).
- `deploy` ist in der Gruppe `docker` und hat damit ohnehin root-gleiche Rechte; geschützt ist der Server durch den SSH-Key. Geht er verloren, bleibt nur die Konsole im Server Control Panel von netcup.
- Sicherheitsupdates spielt `unattended-upgrades` täglich ein, startet den Server aber nicht neu. Ein neuer Kernel wirkt erst nach `sudo reboot`; die Container starten danach von selbst.

## Deployment

Nach jedem Merge auf `main` rollt der Workflow „Deployment“ (`.github/workflows/deploy.yml`, Konzept § 4.10, ADR 0004) den neuen Stand aus, sobald die CI für diesen Commit grün ist und das Image `ghcr.io/sproxs/jobfinder:sha-<kurzer SHA>` in der Registry liegt. Er verbindet sich per SSH als `deploy` mit dem Server, kopiert `bin/deploy.sh` und `compose.prod.yaml` nach `/opt/jobfinder` und ruft dort `deploy.sh sha-<kurzer SHA>` auf. Nie für Pull Requests, nie zwei gleichzeitig. Ist `main` inzwischen weiter, überspringt er den älteren Stand; der neuere folgt mit seiner eigenen CI.

`deploy.sh <tag>` bricht beim ersten Fehler ab, dann ist der Workflow rot:

1. Dump der Datenbank nach `/backups/vor-deploy-<Datum>-<Uhrzeit>.dump` (Volume `backups`, erstellt im Container `db`). Die letzten 3 bleiben. Die wöchentlichen Backups (`jobfinder-*.dump`), ihr Aufräumen und der Drive-Spiegel sehen diese Dateien nicht.
2. Image `<JOBFINDER_IMAGE>:<tag>` ziehen; es lädt schon während des Dumps im Hintergrund, ein Fehler bricht trotzdem erst hier ab. Ein Image von vor #157 lehnt das Skript hier ab (siehe „Rollback“)
3. Migrations mit dem neuen Image (`compose run`), während der alte Stand noch läuft. Scheitert eine, bleibt alles beim alten
4. `web` und `app` ohne Unterbrechung wechseln. `web` (Nginx) und `app` (php-fpm) gehören paarweise zusammen; `deploy.sh` zählt bei jedem Deployment einen Stand weiter (`JOBFINDER_STAND` in `.env.local`), und jedes `web` reicht PHP-Anfragen nur an das `app` mit demselben Stand weiter. Ablauf: Caddy auf den laufenden `web`-Container festlegen, ein zweites Paar mit dem neuen Image starten, seinen Healthcheck abwarten (das neue `web` liefert mit dem neuen `app` die Anmeldeseite aus, ohne Caddy; alle 0,5 s, höchstens 3 Minuten), Caddy auf das neue `web` umschalten und die Anmeldeseite über Caddy prüfen, `JOBFINDER_IMAGE_TAG=<tag>` und `JOBFINDER_STAND` in `.env.local` schreiben, die Anfragen am bisherigen `web` zu Ende laufen lassen (höchstens 60 s) und das bisherige Paar beenden. Scheitert der Healthcheck oder die Prüfung über Caddy, bleibt das bisherige Paar aktiv, das neue wird entfernt, und das Skript bricht ab (Rollback); `worker` und `scheduler` laufen dann unverändert weiter. `caddy` läuft bei alledem weiter, außer sein Caddyfile (Abschnitt `configs:` in `compose.prod.yaml`) hat sich geändert: Docker Compose legt einen Container wegen eines geänderten Config-Inhalts allein nicht neu an, er liefe mit dem alten Caddyfile weiter. Deshalb schreibt `deploy.sh` den Hash des Abschnitts als `JOBFINDER_CADDYFILE_STAND` in `.env.local`, `compose.prod.yaml` setzt ihn als Label an `caddy`, und ein geänderter Hash ersetzt den Container zu Beginn von Schritt 4. Nach einer Änderung am Caddyfile von Hand deshalb `deploy.sh <laufender Tag>` aufrufen oder `docker compose up -d --force-recreate caddy`
5. `worker` und `scheduler` stoppen, erst danach mit dem neuen Image starten (nie zwei gleichzeitig), und prüfen, dass `app`, `web`, `worker` und `scheduler` je einmal mit dem neuen Image laufen. Der Worker schließt beim Stoppen die laufende Message ab und hat dafür 5 Minuten (`stop_grace_period` in `compose.prod.yaml`, `deploy.sh` stoppt mit derselben Frist; PO-Entscheidung vom 12.12.2026, #153). Das Deployment wartet hier so lange, wie die Message braucht; die Seite ist dabei schon gewechselt und erreichbar. Endet der Worker nach 5 Minuten trotzdem hart, warnt das Skript und macht weiter; die Message wird nach einer Stunde erneut zugestellt und läuft dann noch einmal
6. `https://<JOBFINDER_DOMAIN>/anmelden` über `127.0.0.1` abrufen, alle 0,5 s, höchstens 3 Minuten lang

Die Seite bleibt während des Deployments erreichbar (#153, ADR 0004). Zwei Ausnahmen: Ändert sich das Caddyfile in `compose.prod.yaml`, legt Schritt 4 den Container `caddy` neu an, und die Seite ist kurz weg. Und läuft beim Deployment kein Paar aus `web` und `app` zum Stand in `.env.local` (Wartungsfenster, erster Start, Container von vor #153), startet Schritt 4 beide ohne Wechsel. Beides trifft einmal das erste Deployment mit #153 (siehe unten).

Nach einem Deployment heißen die Container `jobfinder-web-2`, `jobfinder-app-2` und so weiter; `docker compose exec app …` und `docker compose logs web` gehen wie bisher über den Namen des Dienstes.

**Migrationen** müssen mit der alten und der neuen Version des Codes funktionieren, denn Schritt 3 läuft, während der alte Stand noch arbeitet (Regel und Beispiele: Konzept § 4.10, „Migrationen“). Was das nicht kann, wird auf mehrere Deployments verteilt (erst erweitern, später aufräumen). Geht auch das nicht, braucht das Deployment ein Wartungsfenster mit Unterbrechung: vor dem Merge des PRs auf dem Server

```bash
ssh deploy@<server>
cd /opt/jobfinder
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local
docker compose stop app worker scheduler
```

und danach mergen. Das Deployment migriert dann ohne laufenden alten Stand und startet `app`, `web`, `worker` und `scheduler` mit dem neuen Image.

Die Statusseite zeigt unter „Version“ den laufenden Image-Tag und den Commit, aus dem das Image gebaut wurde (mit Link).

**Erster Deploy nach #153** (Deployment ohne Unterbrechung): Der Workflow kopiert die neue `compose.prod.yaml` und das neue `deploy.sh` auf den Server. Dieses eine Mal ist die Seite noch für einige Sekunden nicht erreichbar: Schritt 4 legt `caddy` neu an (sein Caddyfile nennt den Upstream jetzt über `JOBFINDER_WEB_UPSTREAM`), und `web` und `app` von vor #153 bilden noch kein Paar (ihr `web` spricht jedes `app` unter dem Namen des Dienstes an, auch ein neues vor dessen Healthcheck), deshalb ersetzt das Skript sie ohne Wechsel. Die Zertifikate liegen im Volume `caddy_data` und bleiben. Danach steht `JOBFINDER_STAND=1` in `.env.local`, und jedes weitere Deployment wechselt ohne Unterbrechung. Die CI spielt genau diesen Übergang durch (Start mit der `compose.prod.yaml` von vor #153, dann Deploy mit den neuen Dateien); auf dem Server ist er damit nicht bestätigt. Antwortet die Seite danach nicht: `cd /opt/jobfinder && export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local && docker compose up -d --force-recreate caddy web app` und die Seite erneut abrufen.

**Rollback auf ein Image von vor #153** geht mit dem heutigen `deploy.sh` und der heutigen `compose.prod.yaml`, solange das Image nach #157 gebaut ist: Den Namen seines `app` trägt `compose.prod.yaml` beim Start von `web` in die Nginx-Konfiguration ein, das Image muss dafür nichts mitbringen.

**Secrets in GitHub** (Repository → Settings → Secrets and variables → Actions), erzeugt von `bin/wizard-server.sh` (Stage „Automatisches Deployment“):

| Secret | Inhalt |
|---|---|
| `DEPLOY_HOST` | IPv4-Adresse des Servers |
| `DEPLOY_SSH_KEY` | privater Deploy-Key (ed25519) für `deploy`; auf dem Server mit `restrict` eingetragen (kein Terminal, keine Weiterleitungen) |
| `DEPLOY_KNOWN_HOSTS` | Host-Keys des Servers als `known_hosts`-Zeilen; ssh verbindet sich nur, wenn sie passen |

Fehlen alle drei, überspringt der Workflow das Deployment nach einem Merge mit einem Hinweis und bleibt grün: Es gibt noch keinen Server. Fehlt nur ein Teil, oder fehlen sie beim Start von Hand, ist er rot und nennt die fehlenden. Die CI selbst braucht keine dieser Secrets.

### Rollback

Jeder Commit auf `main` hat ein eigenes Image `sha-<kurzer SHA>` (Liste: GitHub → Packages → jobfinder). Der laufende Tag steht auf der Statusseite und in `.env.local`.

**Ohne Datenbank** (der Code war fehlerhaft, das Schema passt noch): den älteren Tag ausrollen, entweder in GitHub unter Actions → Deployment → Run workflow (Branch `main`, Tag eintragen) oder auf dem Server:

```bash
ssh deploy@<server>
/opt/jobfinder/deploy.sh sha-1a2b3c4
```

Migrations laufen dabei nicht zurück. Der ältere Code arbeitet dann mit dem neueren Schema; das geht, solange die Migrationen dazwischen nur hinzufügen.

**Grenze bei #288** (Entscheidung des PO vom 26.12.2026, PR #291): Eine KI-Freigabe nur für Anschreiben liest eine Version vor #288 als Freigabe für Bewerten und Vorausfüllen, die auf Zustimmung wartet. Stimmt der Jobsuchende dort zu, liefen Bewerten und Vorausfüllen über den Key des Admins, obwohl er sie nicht freigegeben hat. Deshalb vor einem Rollback auf einen Tag von vor #288 erst prüfen, ob es offene Freigaben nur für Anschreiben gibt, und sie beenden:

```bash
ssh deploy@<server>
cd /opt/jobfinder
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local
BEDINGUNG="beendet_am IS NULL AND bewerten_erteilt_am IS NULL AND vorausfuellen_erteilt_am IS NULL AND anschreiben_erteilt_am >= erteilt_am"
# 1. Prüfen: welche Konten betrifft es?
docker compose exec -u www-data app bin/console dbal:run-sql "SELECT f.id, j.email FROM ki_freigabe f JOIN jobsuchender j ON j.id = f.jobsuchender_id WHERE $BEDINGUNG"
# 2. Nur wenn Zeilen kamen: beenden (wie das Ausschalten in der Kontenliste, aber ohne Mail)
docker compose exec -u www-data app bin/console dbal:run-sql "UPDATE ki_freigabe SET beendet_am = date_trunc('second', now() AT TIME ZONE 'Europe/Berlin'), anschreiben_erteilt_am = NULL, anschreiben_zugestimmt_am = NULL WHERE $BEDINGUNG"
```

Danach den älteren Tag wie oben ausrollen. Der Jobsuchende sieht in der App den Hinweis auf die beendete Freigabe; eine Mail bekommt er nicht, die schreibt der Admin bei Bedarf selbst. Nach dem Rollback zurück kann der Admin Anschreiben in der Kontenliste neu freigeben. Bei einem Rollback mit Datenbank auf einen Dump von vor #288 entfällt der Schritt, denn darin gibt es solche Freigaben nicht.

**Grenze bei #157:** Images von vor #157 starten nginx und php-fpm über Supervisor in einem Container und passen nicht zur heutigen `compose.prod.yaml` mit dem eigenen Container `web`. `deploy.sh` bricht bei so einem Tag im Schritt 2 ab, der laufende Stand bleibt. Wer wirklich so weit zurück muss, nimmt `compose.prod.yaml` und `bin/deploy.sh` aus dem Commit des Images dazu und entfernt den Container `web`:

```bash
# auf dem eigenen Rechner, im Repo; 1a2b3c4 ist der Commit des Images sha-1a2b3c4
git show 1a2b3c4:compose.prod.yaml > /tmp/compose.prod.yaml
git show 1a2b3c4:bin/deploy.sh > /tmp/deploy.sh
scp /tmp/compose.prod.yaml /tmp/deploy.sh deploy@<server>:/opt/jobfinder/
ssh deploy@<server>
chmod +x /opt/jobfinder/deploy.sh
/opt/jobfinder/deploy.sh sha-1a2b3c4
cd /opt/jobfinder && docker compose -f compose.prod.yaml --env-file .env.local up -d --remove-orphans   # entfernt web
```

Das nächste automatische Deployment bringt den heutigen Aufbau zurück. Geübt ist dieser Weg nicht (die CI prüft nur, dass `deploy.sh` ein solches Image ablehnt).

**Mit Datenbank** (eine Migration oder der neue Code hat Daten beschädigt): den Dump einspielen, den `deploy.sh` vor dem fehlerhaften Deployment geschrieben hat, und danach den älteren Tag ausrollen. Alles, was seit diesem Dump dazukam, ist weg.

```bash
ssh deploy@<server>
cd /opt/jobfinder
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local
docker compose exec app ls -l /backups          # vor-deploy-…: Zeitpunkt des fehlerhaften Deployments
docker compose cp app:/backups/vor-deploy-2026-12-08-143000.dump ~/   # Kopie, falls weitere Deployments folgen
docker compose stop worker scheduler
docker compose exec -u www-data app bin/console app:backup:wiederherstellen vor-deploy-2026-12-08-143000.dump --force
./deploy.sh sha-1a2b3c4                         # älterer Tag; startet worker und scheduler wieder
```

Weil jedes Deployment (auch das Rollback) einen neuen Dump schreibt und nur 3 bleiben, vorher eine Kopie ziehen. Das Wiederherstellen entfernt auch die Tabellen, die eine Migration des fehlerhaften Deployments angelegt hat, denn sie stehen nicht im Dump (Abschnitt „Backups“). `deploy.sh` migriert danach mit dem älteren Image; das Schema aus dem Dump passt zu ihm.

Die CI spielt `deploy.sh` bei jedem PR durch, mit einer lokalen Registry und Caddy mit interner CA statt SSH und Let's Encrypt: erster Start im Stand von vor #153 (`.github/ci/vor-153/compose.prod.yaml`), erster Deploy danach mit den neuen Dateien (`caddy` wird neu angelegt, `web` und `app` werden einmal ohne Wechsel ersetzt), Deploy (`caddy` läuft weiter), beide Rollbacks, die letzten 3 Dumps und den Abbruch bei einem unbekannten Tag und bei einem Image von vor #157 (`.github/ci/deploy-test.sh`). Zum Deployment ohne Unterbrechung prüft sie: Während eines Deployments schickt eine Schleife fortlaufend Anfragen an die Anmeldeseite, keine scheitert; das neue Paar aus `web` und `app` startet, bevor das bisherige endet, und `worker` und `scheduler` enden, bevor ihre Nachfolger starten (Ereignisse von Docker); ein Image, dessen `app` die Anmeldeseite nicht liefert, lässt das bisherige Paar aktiv und bricht mit Rollback ab, ohne dass eine Anfrage scheitert; ein überzähliges Paar und ein Deployment ohne laufende `app` gehen gut aus; eine Message, die beim Wechsel noch läuft und länger als 10 s braucht, schließt der Worker ab, bevor er endet (Exit-Code 0, die Message ist danach aus dem Transport gelöscht).

## Prüfen

```bash
docker compose exec -u www-data app composer check
```

Die Tests laufen parallel mit ParaTest, ein Prozess je CPU-Kern. Jeder Prozess legt beim Start seine eigene Test-Datenbank (`jobfinder_test1`, `jobfinder_test2`, …) an und migriert sie; jeder Test leert die Tabellen vorher. Ein einzelner Lauf mit `vendor/bin/phpunit` nutzt `jobfinder_test` (`composer test:db` legt sie an).

`composer check` führt nacheinander aus:

- `composer test`: PHPUnit, parallel mit ParaTest
- `composer phpstan`: PHPStan, Level max, mit Symfony- und Doctrine-Extension
- `composer cs`: PHP-CS-Fixer mit `@Symfony` (nur prüfen; beheben mit `composer cs:fix`)

Die CI (`.github/workflows/ci.yml`) prüft auf jedem PR und auf `main` direkt auf dem Runner, in zwei parallelen Jobs: „PHPUnit (parallel)“ (PHP 8.5, Postgres im Arbeitsspeicher) und „PHPStan, PHP-CS-Fixer, ShellCheck“. Im gebauten Docker-Compose-Setup läuft `composer check` nur bei Push auf `main`; auf PRs prüft der Smoke-Test dort Start, Migrationen, Worker (auch, dass sie beim Stoppen nicht 10 s hängen), Anmeldeseite und Backup. Außerdem baut sie das Produktions-Image, startet `compose.prod.yaml` mit Caddy (interne CA) und prüft die Anmeldeseite per HTTPS sowie Worker und Scheduler. Auf `main` pusht sie das Image danach in die Registry (siehe „Produktion“).

### Cloud-Sitzungen

In Cloud-Sitzungen (Claude Code im Web, geplante Aufgaben) läuft `composer check` mit einem Befehl, ohne Umweg über die CI:

```bash
bin/check-cloud.sh          # composer check
bin/check-cloud.sh test     # andere Composer-Skripte gehen auch
```

Die Sitzung hat nur PHP 8.3, keinen laufenden Docker-Daemon, und Zip-Downloads von GitHub sind dort gesperrt (403). Das Skript

1. startet bei Bedarf den Docker-Daemon (Log unter `~/.cache/jobfinder-check/dockerd.log`),
2. baut einmalig das Werkzeug-Image `docker/check/Dockerfile`: PHP 8.5 als CLI mit gd, intl, pcntl, pdo_pgsql und zip, Composer, Git, qpdf, rclone in der Version aus dem `Dockerfile` und den PostgreSQL-Client 18 (`pg_dump`, `pg_restore`, `psql` aus dem Image `postgres:18-trixie`, für die Tests von Sichern und Wiederherstellen). Gebaut wird im Host-Netz über den Proxy der Sitzung; dessen CA kommt als Build-Secret herein und landet nicht im Image,
3. füllt den Composer-Cache mit `bin/composer-cache-aus-git.sh`: Jeder Commit aus `composer.lock` wird per `git fetch --depth 1` geholt und als Zip dort abgelegt, wo Composer die Datei der Dist-URL sucht. `composer install --prefer-dist` lädt danach nichts mehr herunter,
4. startet PostgreSQL 18 aus `docker/check/compose.yaml` unter eigenem Projektnamen (`jobfinder-check-<Arbeitsbaum>-<PID>`), Daten im Arbeitsspeicher, auf einem zufälligen Port an `127.0.0.1`,
5. führt im Werkzeug-Image `composer install` und `composer check` aus, mit dem Projektordner unter `/app`, und räumt Container und Datenbank danach ab.

Mehrere Läufe aus verschiedenen Arbeitsbäumen dürfen gleichzeitig laufen; sie teilen sich nur Image und Composer-Cache (`~/.cache/jobfinder-check/composer`). `vendor/` landet im jeweiligen Arbeitsbaum. Lehnt Docker Hub einen Pull mit 429 ab, versucht das Skript Image-Build und Datenbankstart bis zu dreimal. Schlägt das Füllen des Caches für ein Paket fehl, bricht der Lauf ab, ohne eine Datei dafür im Cache zu hinterlassen. Hat ein Paket in `composer.lock` kein Zip als Dist oder lässt sich keine Git-URL bestimmen (weder Quelle noch GitHub-Zipball als Dist-URL), bricht das Skript vor dem ersten Download ab und nennt alle betroffenen Pakete; Metapakete haben nichts zum Herunterladen und werden übersprungen. Der erste Lauf einer frischen Sitzung dauert gut 3 Minuten (davon etwa 75 s für das Image und 25 s für den Cache), weitere Läufe gut 1,5 Minuten.
