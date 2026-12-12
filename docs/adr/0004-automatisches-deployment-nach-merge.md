# Automatisches Deployment nach jedem Merge auf `main`

> Nachtrag vom 11.12.2026: Mit der offenen Beta ([ADR 0007](0007-offene-beta.md)) gibt es mehrere Nutzer, damit ist die Bedingung unten unter „Consequences“ („ein Deployment ohne Unterbrechung kommt erst, wenn es mehrere Nutzer gibt“) erfüllt. Vom PO am 11.12.2026 entschieden: Das Deployment ohne Unterbrechung kommt vor dem Öffnen der Beta (#153); wie, legt #153 fest. Bis dahin gilt der Ablauf unten mit der kurzen Unterbrechung beim Neustart.

> Nachtrag vom 12.12.2026 (#153): Das Deployment unterbricht die Seite nicht mehr. Statt `web` und `app` neu zu starten, startet das Deploy-Skript ein zweites Paar aus `web` und `app` mit dem neuen Image neben dem bisherigen; Caddy leitet erst an das neue `web` weiter, wenn es zusammen mit dem neuen `app` die Anmeldeseite ausliefert (Healthcheck), danach laufen die Anfragen am bisherigen Paar zu Ende und es endet. Scheitert der Healthcheck, bleibt das bisherige Paar aktiv und das Deployment bricht mit Rollback ab. `worker` und `scheduler` werden erst gestoppt und dann neu gestartet, laufen also nie doppelt; der Worker hat beim Stoppen 5 Minuten, um die laufende Message abzuschließen (PO-Entscheidung vom 12.12.2026). Einzelheiten unter „Deployment ohne Unterbrechung“ unten und im Konzept § 4.10.

Der Jobfinder läuft auf einem eigenen VPS. Neuer Code kommt dort ohne Handgriff an: Nach jedem Push auf `main` baut die CI ein Produktions-Image, legt es in der GitHub Container Registry ab und deployt es nach grüner CI per SSH auf den Server. Vor jedem Deploy sichert ein Dump die Datenbank, danach laufen die Migrations und `app`, `web`, `worker` und `scheduler` starten neu; `caddy` wird nur neu angelegt, wenn sich sein Caddyfile geändert hat (`web` und das Neuanlegen von `caddy` seit #157).

Der Grund: Tickets setzt eine geplante Aufgabe um, eine zweite prüft die PRs und mergt sie. Müsste der PO danach jedes Mal von Hand deployen, liefe der Server dem Code hinterher, und Worker und Scheduler arbeiteten mit altem Code weiter. Weil das Image in der CI entsteht, braucht der kleine VPS nichts zu bauen.

## Considered Options

- **Deployment per Befehl von Hand**: Die CI baut das Image, der PO startet das Deployment. Abgelehnt, weil es den automatischen Ablauf aus Ticket-Starter und PR-Wächter an der letzten Stelle unterbricht.
- **`git pull` und Bauen auf dem Server**: kein Registry nötig. Abgelehnt, weil der VPS mit 4 GB RAM dafür knapp ist, das Bauen länger dauert und der Server Zugriff auf das Repo bräuchte.

## Consequences

- Was der PR-Wächter mergt, ist kurz danach live. Die Prüfung vor dem Merge (CI, Abnahmekriterien) ist damit auch die Prüfung vor dem Deploy.
- Migrations laufen automatisch. Eine fehlerhafte Migration lässt sich nur über den Dump vor dem Deploy zurückdrehen; ein Rollback per älterem Image-Tag dreht das Schema nicht zurück.
- GitHub braucht einen SSH-Zugang zum Server (eigener Deploy-Key als Secret). Die Secrets der App bleiben in `.env.local` auf dem Server.
- Während des Neustarts ist die Seite kurz nicht erreichbar. Für einen Nutzer ist das in Ordnung; ein Deployment ohne Unterbrechung kommt erst, wenn es mehrere Nutzer gibt. (Überholt durch #153, siehe unten.)

## Deployment ohne Unterbrechung (#153, 12.12.2026)

Ein Server, ein Compose-Projekt, Caddy davor, dahinter `web` (Nginx) und `app` (php-fpm) aus demselben Image (#157): Das Deploy-Skript wechselt `web` und `app` als Paar selbst, ohne weiteres Werkzeug.

1. Caddy wird auf den laufenden `web`-Container festgelegt (`caddy reload` mit dem Namen des Containers als Upstream). Im Normalzustand ist der Upstream der Dienst `web`, also jeder Container dieses Dienstes.
2. Ein zweites Paar aus `web` und `app` startet mit dem neuen Image (`docker compose up --no-recreate --scale app=2 --scale web=2`). Es bekommt noch keine Anfragen: Caddy kennt das neue `web` nicht, und das bisherige `web` erreicht das neue `app` nicht. Dafür zählt das Skript bei jedem Deployment einen Stand weiter (`JOBFINDER_STAND` in `.env.local`); `app` trägt im Docker-Netz den Alias `app-stand-<n>`, und `web` reicht PHP-Anfragen genau an diesen Namen weiter statt an den Dienst `app`.
3. Healthcheck: Das Skript ruft im neuen `web` die Anmeldeseite ab (Nginx, das neue php-fpm und Datenbank, ohne Caddy), alle 0,5 s, höchstens 3 Minuten.
4. Caddy schaltet um: Neue Anfragen gehen an das neue `web` (`lb_policy first`), das bisherige steht noch in der Konfiguration, damit Caddy seine laufenden Anfragen zählt. Das Skript prüft die Anmeldeseite über Caddy, schreibt Tag und Stand in `.env.local`, wartet, bis am bisherigen `web` keine Anfrage mehr läuft (höchstens 60 s), beendet erst das bisherige `web`, dann das bisherige `app`, und stellt Caddy auf den Dienst `web` zurück.
5. `worker` und `scheduler`: stoppen, prüfen, dass keiner mehr läuft, dann mit dem neuen Image starten. Der Worker schließt beim Stoppen die laufende Message ab und hat dafür 5 Minuten statt der 10 s von Docker (vom PO am 12.12.2026 entschieden: `stop_grace_period: 5m` und `docker compose stop -t 300`); endet er trotzdem hart, warnt das Skript, und die Message läuft später noch einmal.

Scheitert Schritt 3 oder die Prüfung in Schritt 4, legt das Skript Caddy wieder auf das bisherige `web` fest, entfernt das neue Paar und bricht ab (Rollback); `worker`, `scheduler` sowie Tag und Stand in `.env.local` sind dann unverändert.

### Considered Options

- **Zwei feste Dienste (blau und grün) mit aktiven Healthchecks von Caddy**: Caddy entschiede selbst, wer Anfragen bekommt. Abgelehnt, weil jeder Befehl und jedes Skript, das heute `app` anspricht (Wizard, Backups, README, CI), die laufende Farbe kennen müsste.
- **Nur `--scale` und Dockers DNS**: Caddy fände beide `web` über den Namen des Dienstes, und jedes `web` beide `app`. Abgelehnt, weil das neue Paar dann Anfragen bekäme, sobald es startet, nicht erst nach dem Healthcheck.
- **Nur `app` wechseln, `web` bleibt**: Abgelehnt, weil `web` die kompilierten Assets des Images ausliefert; sie müssen zum Code in `app` passen.
- **`web` kennt sein `app` über den Namen des Containers**: Abgelehnt, weil der Name nach `docker compose down` und `up` ein anderer ist als der in `.env.local`; der Stand gilt dagegen für jedes Paar, das Compose aus `.env.local` anlegt.
- **Den Namen des `app` im Image einstellbar machen** (Skript im Image statt Befehl in `compose.prod.yaml`): Abgelehnt, weil ein Rollback auf ein Image von vor #153 dann nicht mehr ginge.
- **Externer Load-Balancer oder zweiter Server**: nicht im Umfang von #153.

### Consequences

- Die Migrations laufen, während der alte Stand noch arbeitet. Jede Migration muss deshalb mit der alten und der neuen Version funktionieren; was das nicht kann, wird auf mehrere Deployments verteilt oder braucht ein Wartungsfenster (Konzept § 4.10, „Migrationen“).
- Während des Wechsels laufen kurz zwei Paare aus `web` und `app`; der Server braucht dafür den Arbeitsspeicher eines zweiten.
- Caddy erreicht `web` im Normalzustand weiter über den Namen des Dienstes. Startet Caddy oder der Server mitten in einem Deployment neu, gilt wieder dieser Normalzustand; ein überzähliges Paar aus einem hart abgebrochenen Deployment wird beim nächsten Deployment entfernt.
- `web` startet über einen Befehl in `compose.prod.yaml`, der den Alias seines `app` in die Nginx-Konfiguration des Containers einträgt. Wer `web` von Hand startet, braucht dieselbe `.env.local`.
- Ein Deployment wartet beim Stoppen des Workers so lange, wie dessen laufende Message braucht, höchstens 5 Minuten. Die Seite ist dann schon gewechselt.
- Eine Änderung am Caddyfile legt den Container `caddy` neu an und unterbricht kurz (`JOBFINDER_CADDYFILE_STAND`, seit #157). Das gilt einmal auch für das erste Deployment mit dieser Fassung; dort werden außerdem `web` und `app` von vor #153 einmal ohne Wechsel ersetzt, weil sie noch kein Paar bilden.
- Die CI belegt es im Job „Deploy-Skript“: Eine Schleife schickt während des Deployments fortlaufend Anfragen, keine scheitert; die Ereignisse von Docker zeigen, dass das neue Paar vor dem Ende des bisherigen startet und `worker` und `scheduler` erst enden und dann starten; ein Image, dessen `app` die Anmeldeseite nicht liefert, löst den Rollback aus; eine Message, die beim Wechsel länger als 10 s läuft, schließt der Worker ab.
