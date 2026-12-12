# Automatisches Deployment nach jedem Merge auf `main`

> Nachtrag vom 11.12.2026: Mit der offenen Beta ([ADR 0007](0007-offene-beta.md)) gibt es mehrere Nutzer, damit ist die Bedingung unten unter „Consequences“ („ein Deployment ohne Unterbrechung kommt erst, wenn es mehrere Nutzer gibt“) erfüllt. Vom PO am 11.12.2026 entschieden: Das Deployment ohne Unterbrechung kommt vor dem Öffnen der Beta (#153); wie, legt #153 fest. Bis dahin gilt der Ablauf unten mit der kurzen Unterbrechung beim Neustart.

> Nachtrag vom 12.12.2026 (#153): Das Deployment unterbricht die Seite nicht mehr. Statt `app` neu zu starten, startet das Deploy-Skript einen zweiten `app`-Container mit dem neuen Image neben dem alten; Caddy leitet erst an ihn weiter, wenn er die Anmeldeseite ausliefert (Healthcheck), danach laufen die Anfragen am alten zu Ende und er endet. Scheitert der Healthcheck, bleibt der alte aktiv und das Deployment bricht mit Rollback ab. `worker` und `scheduler` werden erst gestoppt und dann neu gestartet, laufen also nie doppelt. Einzelheiten unter „Deployment ohne Unterbrechung“ unten und im Konzept § 4.10.

Der Jobfinder läuft auf einem eigenen VPS. Neuer Code kommt dort ohne Handgriff an: Nach jedem Push auf `main` baut die CI ein Produktions-Image, legt es in der GitHub Container Registry ab und deployt es nach grüner CI per SSH auf den Server. Vor jedem Deploy sichert ein Dump die Datenbank, danach laufen die Migrations und `app`, `worker` und `scheduler` starten neu.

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

Ein Server, ein Compose-Projekt, Caddy davor: Das Deploy-Skript wechselt `app` selbst, ohne weiteres Werkzeug.

1. Caddy wird auf den laufenden `app`-Container festgelegt (`caddy reload` mit dem Namen des Containers als Upstream). Im Normalzustand ist der Upstream der Dienst `app`, also jeder Container dieses Dienstes.
2. Ein zweiter `app`-Container startet mit dem neuen Image (`docker compose up --no-recreate --scale app=2`). Er bekommt noch keine Anfragen.
3. Healthcheck: Das Skript ruft im neuen Container die Anmeldeseite ab (Nginx, PHP-FPM und Datenbank, ohne Caddy), alle 0,5 s, höchstens 3 Minuten.
4. Caddy schaltet um: Neue Anfragen gehen an den neuen Container (`lb_policy first`), der alte steht noch in der Konfiguration, damit Caddy seine laufenden Anfragen zählt. Das Skript prüft die Anmeldeseite über Caddy, schreibt den Tag in `.env.local`, wartet, bis am alten keine Anfrage mehr läuft (höchstens 60 s), beendet ihn und stellt Caddy auf den Dienst `app` zurück.
5. `worker` und `scheduler`: stoppen, prüfen, dass keiner mehr läuft, dann mit dem neuen Image starten.

Scheitert Schritt 3 oder die Prüfung in Schritt 4, legt das Skript Caddy wieder auf den alten Container fest, entfernt den neuen und bricht ab (Rollback); `worker`, `scheduler` und der Tag in `.env.local` sind dann unverändert.

### Considered Options

- **Zwei feste Dienste (`app-blau`, `app-gruen`) mit aktiven Healthchecks von Caddy**: Caddy entschiede selbst, wer Anfragen bekommt. Abgelehnt, weil jeder Befehl und jedes Skript, das heute `app` anspricht (Wizard, Backups, README, CI), die laufende Farbe kennen müsste.
- **Nur `--scale app=2` und Dockers DNS**: Caddy fände beide Container über den Namen `app`. Abgelehnt, weil der neue Container dann Anfragen bekäme, sobald er startet, nicht erst nach dem Healthcheck.
- **Externer Load-Balancer oder zweiter Server**: nicht im Umfang von #153.

### Consequences

- Die Migrations laufen, während der alte Stand noch arbeitet. Jede Migration muss deshalb mit der alten und der neuen Version funktionieren; was das nicht kann, wird auf mehrere Deployments verteilt oder braucht ein Wartungsfenster (Konzept § 4.10, „Migrationen“).
- Während des Wechsels laufen kurz zwei `app`-Container; der Server braucht dafür den Arbeitsspeicher eines zweiten.
- Caddy erreicht `app` im Normalzustand weiter über den Namen des Dienstes. Startet Caddy oder der Server mitten in einem Deployment neu, gilt wieder dieser Normalzustand; ein überzähliger `app`-Container aus einem hart abgebrochenen Deployment wird beim nächsten Deployment entfernt.
- Eine Änderung am Caddyfile ersetzt den Container `caddy` und unterbricht kurz (Label `jobfinder.caddyfile` in `compose.prod.yaml`). Das gilt einmal auch für das erste Deployment mit dieser Fassung.
- Die CI belegt es im Job „Deploy-Skript“: Eine Schleife schickt während des Deployments fortlaufend Anfragen, keine scheitert; die Ereignisse von Docker zeigen, dass der neue `app`-Container vor dem Ende des alten startet und `worker` und `scheduler` erst enden und dann starten; ein Image, dessen `app` die Anmeldeseite nicht liefert, löst den Rollback aus.
