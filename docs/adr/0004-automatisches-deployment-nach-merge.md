# Automatisches Deployment nach jedem Merge auf `main`

> Nachtrag vom 11.12.2026: Mit der offenen Beta ([ADR 0007](0007-offene-beta.md)) gibt es mehrere Nutzer, damit ist die Bedingung unten unter „Consequences“ („ein Deployment ohne Unterbrechung kommt erst, wenn es mehrere Nutzer gibt“) erfüllt. Vom PO am 11.12.2026 entschieden: Das Deployment ohne Unterbrechung kommt vor dem Öffnen der Beta (#153); wie, legt #153 fest. Bis dahin gilt der Ablauf unten mit der kurzen Unterbrechung beim Neustart.

Der Jobfinder läuft auf einem eigenen VPS. Neuer Code kommt dort ohne Handgriff an: Nach jedem Push auf `main` baut die CI ein Produktions-Image, legt es in der GitHub Container Registry ab und deployt es nach grüner CI per SSH auf den Server. Vor jedem Deploy sichert ein Dump die Datenbank, danach laufen die Migrations und `app`, `web`, `worker` und `scheduler` starten neu; `caddy` wird nur neu angelegt, wenn sich sein Caddyfile geändert hat (`web` und das Neuanlegen von `caddy` seit #157).

Der Grund: Tickets setzt eine geplante Aufgabe um, eine zweite prüft die PRs und mergt sie. Müsste der PO danach jedes Mal von Hand deployen, liefe der Server dem Code hinterher, und Worker und Scheduler arbeiteten mit altem Code weiter. Weil das Image in der CI entsteht, braucht der kleine VPS nichts zu bauen.

## Considered Options

- **Deployment per Befehl von Hand**: Die CI baut das Image, der PO startet das Deployment. Abgelehnt, weil es den automatischen Ablauf aus Ticket-Starter und PR-Wächter an der letzten Stelle unterbricht.
- **`git pull` und Bauen auf dem Server**: kein Registry nötig. Abgelehnt, weil der VPS mit 4 GB RAM dafür knapp ist, das Bauen länger dauert und der Server Zugriff auf das Repo bräuchte.

## Consequences

- Was der PR-Wächter mergt, ist kurz danach live. Die Prüfung vor dem Merge (CI, Abnahmekriterien) ist damit auch die Prüfung vor dem Deploy.
- Migrations laufen automatisch. Eine fehlerhafte Migration lässt sich nur über den Dump vor dem Deploy zurückdrehen; ein Rollback per älterem Image-Tag dreht das Schema nicht zurück.
- GitHub braucht einen SSH-Zugang zum Server (eigener Deploy-Key als Secret). Die Secrets der App bleiben in `.env.local` auf dem Server.
- Während des Neustarts ist die Seite kurz nicht erreichbar. Für einen Nutzer ist das in Ordnung; ein Deployment ohne Unterbrechung kommt erst, wenn es mehrere Nutzer gibt.
