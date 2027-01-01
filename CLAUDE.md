# Jobfinder – Regeln für die Umsetzung

Symfony 7.4 (LTS) · PostgreSQL · Docker Compose · Twig + Symfony UX/Turbo. Der Nutzer ist Product Owner und einziger Reviewer.

## Wo was steht

- `CONTEXT.md`: Glossar. Lesen, bevor du Klassen, Felder oder Texte benennst.
- `docs/konzept-phase-1.md`: Fachregeln, Pipeline, Datenmodell, Roadmap. Lesen: den Abschnitt, den dein Ticket verlinkt.
- `docs/adr/`: Grundsatzentscheidungen. Lesen, bevor du an Filtern, Sichtung oder Bewertung arbeitest.
- `docs/quellen.md`: Felder, Limits und Eigenheiten der Quellen. Lesen, bevor du an einem Quellen-Adapter arbeitest.
- `docs/design/`: Gestaltung des neuen Designs: `regeln.md` (Passungszeichen, Farben, Schriften, Formen, Abstände, Ton), `entwurf/` (der Entwurf als Dateien), `funktionen.md` (jede heutige Funktion mit Ticket und neuem Ort). Lesen, bevor du an der Oberfläche arbeitest.
- `.claude/skills/`: Design-Skills zum Prüfen (`frontend-design`, `impeccable`, `web-design-guidelines`, `ux-heuristics`), Herkunft je in `HERKUNFT.md`.
- `PROGRESS.md`: was nirgends sonst steht: Betrieb, bekannte Lücken, offene Fragen.
- `docs/archiv/progress-bis-2026-12-11.md`: alter Inhalt von `PROGRESS.md` bis vor #156, Stand 12.12.2026 (Erledigt, Abweichungen vom Konzept), nicht mehr gepflegt. Nur bei Bedarf lesen, etwa um eine frühere Entscheidung nachzuschlagen; nicht beim Sitzungsstart.
- **GitHub Issues**: die Tickets. Ein Ticket = eine Sitzung = ein PR.
- **Draft-PRs** mit Abschnitt „Übergabe“: angefangene Tickets aus früheren Sitzungen.

## Sitzungsstart

1. `PROGRESS.md` lesen.
2. Offene PRs prüfen (`gh pr list`). Gibt es einen Draft-PR zu deinem Ticket, setzt du dort fort: Übergabe und Review-Kommentare lesen, auf dessen Branch wechseln.
3. Sind alle Tickets unter „Blockiert durch“ geschlossen? Wenn nicht, anhalten und den Nutzer fragen.
4. `composer check` auf dem Ausgangsstand ausführen. Ist er schon rot, ist das die erste Meldung an den Nutzer.

## Ablauf pro Ticket

1. **Verstehen:** Issue mit allen verlinkten Abschnitten lesen. Fertig, wenn jedes Abnahmekriterium einem geplanten Test oder einer Prüfung zugeordnet ist. Was sich nicht zuordnen lässt, ist eine Frage (siehe „Abweichungen“).
2. **Branch** `ticket/<nr>-<kurzname>` vom aktuellen `main`.
3. **Fachlogik test-first:** Test schreiben und *rot* sehen, dann minimal implementieren bis *grün*, dann aufräumen. Gilt für Normalisieren, Zuordnen, Sichten (Keywords, Entfernung, Gehalts-Regex, Vermittler-Muster), Bewerbungsstand und Auswahl der Tagesmail.
4. **Adapter, Infrastruktur, UI** umsetzen. Quellen-Adapter testen gegen gespeicherte echte Antworten in `tests/Fixtures/<quelle>/`.
5. **Prüfen:** `composer check` (PHPUnit, PHPStan Level max, PHP-CS-Fixer) läuft grün. In Cloud-Sitzungen mit `bin/check-cloud.sh` (README, Abschnitt „Cloud-Sitzungen“). Bei UI-Änderungen: einmal im Browser durchklicken, Screenshot für den PR.
6. **Doku nachziehen:** `CONTEXT.md`, Konzept, ADRs und `docs/quellen.md` anpassen, wenn das Ticket sie berührt. `PROGRESS.md` nur anpassen, wenn das Ticket Betrieb, eine bekannte Lücke oder eine offene Frage berührt (siehe unten).
7. **PR öffnen** gegen `main` nach `.github/pull_request_template.md`, mit `Closes #<nr>`. Fertig, wenn die CI grün ist und im PR jedes Abnahmekriterium mit Beleg abgehakt ist. Den Merge macht der Nutzer.

## Gestaltung

- Die Gestaltung steht in `docs/design/` fest. Die Skills unter `.claude/skills/` helfen beim Prüfen (Kontrast, Tastatur, Verständlichkeit, typische Fehler), sie ersetzen die Regeln nicht, schlagen keine neue Richtung vor und stellen dem Nutzer keine Designfragen. Was `docs/design/` nicht beantwortet, ist eine kleine Entscheidung nach dem Vorbild des Entwurfs; nur was die Regeln ändert, geht als Frage an den Nutzer.
- Bis zum Umschalten auf das neue Design (#361) gehen nur Fehler und Tickets zum automatischen Bewerben vor. Andere neue Funktionen mit Oberfläche warten (Entscheidung E14 des PO vom 01.01.2027).
- Bis zum Umschalten (#361) ändern Tickets mit Oberfläche beide Fassungen: die alte Vorlage unter `templates/` und, sobald es sie gibt, die neue unter `templates/neu/` (gleicher Pfad). Das neue Design sehen bis dahin nur Admins, die es in den Einstellungen („Neues Design ansehen“) für ihr Gerät einschalten. Wie es technisch aufgebaut ist (Rahmen, Stylesheet je Bereich, Bausteine), steht in `docs/design/regeln.md`, Abschnitt 8.

## Sitzungsende ohne fertiges Ticket

Endet eine Sitzung, bevor das Ticket fertig ist (Kontext voll, Unterbrechung, offene Frage):
1. Stand committen (`wip: …`) und pushen.
2. Draft-PR öffnen oder aktualisieren mit Abschnitt **Übergabe**:
   - **Erledigt:** welche Abnahmekriterien schon erfüllt sind
   - **Nächster Schritt:** konkret genug, dass eine neue Sitzung ohne Rückfrage loslegen kann
   - **Annahmen & offene Fragen**
   - **Zustand:** welche Tests rot sind und warum
3. `PROGRESS.md` bleibt unverändert, `main` hat sich ja nicht geändert.

## Abweichungen

Passen Konzept, Glossar oder Ticket nicht zur Realität, entscheidet die Größe der Abweichung.

**Groß: anhalten und den Nutzer fragen**, mit Optionen und einer Empfehlung. Groß ist alles, was
- einen Glossarbegriff oder seine Bedeutung ändert,
- eine Fachregel aus dem Konzept ändert (Filtern, Zuordnen, Sichten, Bewerten, Tagesmail, Bewerbungsstand),
- ein fachlich bedeutsames Feld im Datenmodell hinzufügt, ändert oder entfernt,
- einer ADR widerspricht oder eine neue verdient,
- eine neue Produktions-Abhängigkeit, einen externen Dienst oder laufende Kosten (LLM-Calls, API-Kontingente) einführt, sofern das Ticket sie nicht schon nennt,
- Sicherheit, Zugang oder personenbezogene Daten betrifft,
- über den Umfang des Tickets hinausgeht.

Nach der Antwort ziehst du die Doku im selben PR nach.

**Klein: selbst entscheiden und vermerken.** Dazu gehören interne Struktur, technische Benennung, Texte und Layout der UI, Dev-Abhängigkeiten und Defaults ohne fachliche Wirkung. Jede kleine Entscheidung steht im PR unter „Entscheidungen“. Legt sie Verhalten fest, das das Konzept beschreibt oder offenlässt, ergänzt der PR die betroffene Stelle im Konzept in einem Satz. Eine eigene Liste im Repo gibt es nicht.

## Code

- **Struktur** nach Symfony-Standard: `src/Controller`, `src/Entity`, `src/Repository`, `src/Service`, `src/Message`, `src/MessageHandler`, `src/Command` usw.
- **Sprache:** Alles mit Fachbedeutung heißt wie im Glossar, deutsch: Entitäten, Properties, Methoden, Tabellen. Technische Rollen sind englisch: `StelleRepository`, `SichtungController`, `BewertungMessageHandler`. Umlaute in Bezeichnern werden ausgeschrieben (`Wiederveroeffentlichung`, `gehaltMin`).
- **Kommentare, Commits, PRs, Issues und Doku** sind deutsch.
- **Entitäten** entstehen mit dem ersten Ticket, das sie braucht.
- **Schemaänderungen** ausschließlich über Doctrine-Migrations. Jede generierte Migration wird gelesen und bei Bedarf korrigiert.
- **Externe Dienste** (Quellen, Nominatim, LLM) nur über ihren eigenen Service mit Interface. Tests laufen ohne Netz gegen Fixtures oder Test-Doubles. Drosselung und Limits laut `docs/quellen.md`.
- **LLM-Prompts** liegen als Dateien unter `prompts/`. Jede inhaltliche Änderung erhöht die `prompt_version`.
- **Fixtures** aus echten Antworten und Mails werden vor dem Commit anonymisiert: Namen (auch in Firmennamen und Bildnachweisen), Mailadressen und Telefonnummern ersetzen.
- **Secrets** stehen nur in `.env.local`. `.env` enthält Platzhalter.

## Commits und PRs

- Commit-Nachrichten im Format Conventional Commits mit deutschem Text: `feat: Sichtung prüft Mindestgehalt`, `fix: …`, `test: …`, `docs: …`, `refactor: …`, `chore: …`, `wip: …`
- Ein PR pro Ticket, Beschreibung nach `.github/pull_request_template.md`.

## Tickets schreiben

Neue Tickets folgen `.github/ISSUE_TEMPLATE/ticket.md`, gehören zu einem Meilenstein und passen in eine Sitzung. Ein Ticket ist ein vertikaler Schnitt mit sichtbarem, testbarem Ergebnis. Ist es größer, wird es geteilt.

## PROGRESS.md

Enthält nur, was nirgends sonst steht, und beschreibt den Stand von `main`, so wie er nach dem Merge des PRs sein wird, nicht Pläne oder Absichten:
- **Kopf:** Datum und höchstens drei Sätze Überblick
- **Betrieb:** Stand des Servers und der Dienste drumherum
- **Bekannte Lücken:** was bewusst fehlt oder halbfertig ist, technische Schulden
- **Offene Fragen:** was auf eine Antwort des Nutzers wartet

Was erledigt ist, zeigen die GitHub-Meilensteine, geschlossene Issues und gemergte PRs; kleine Entscheidungen stehen im PR (siehe „Abweichungen“).

Ein PR ändert die Datei nur, wenn er Betrieb, eine bekannte Lücke oder eine offene Frage hinzufügt, ändert oder erledigt. Sonst bleibt sie unverändert. Stimmt ein Eintrag nicht mehr mit dem Code überein, korrigierst du ihn im selben PR.
