# Jobfinder – Konzept Phase 1: Stellen finden, prüfen, bewerten

Stand: 11.12.2026. Begriffe gemäß `CONTEXT.md`, Grundsatzentscheidungen in `docs/adr/`, Fakten zu den Quellen in `docs/quellen.md`.

## 1. Ziel

Ein Webtool, das laufend Anzeigen aus mehreren Quellen einsammelt, sie zu Stellen zusammenführt, jede Stelle gegen meine Suchprofile prüft (Sichtung) und die Treffer gegen mein Kandidatenprofil bewertet. Die Treffer stehen in einer Liste, in der ich meinen Bewerbungsstand pflege. Einmal täglich kommt eine Tagesmail mit den neuen Treffern.

**Nicht in Phase 1:** Bewerbungen ausfüllen oder abschicken, Anschreiben, Bewerbungsmappe, Lernen aus Verwerfgründen.

## 2. Entscheidungen

| Thema | Entscheidung |
|---|---|
| Nutzer | Offene Beta für alle, die den Link finden ([ADR 0007](adr/0007-offene-beta.md)): Registrierung mit Bestätigungsmail, pro IP gedrosselt, per Admin-Schalter offen/zu; die erste Registrierung verlangt ein Setup-Token aus der Server-Konfiguration; Passwort vergessen per Mail-Link; Konto löschen mit 7 Tagen Löschfrist; keine Obergrenzen pro Konto und keine Höchstzahl an Konten; Datenmodell mehrbenutzerfähig |
| Mailversand | Gmail SMTP mit App-Passwort, über den Worker: Bestätigung, Passwort zurücksetzen, Löschung (aus M6 vorgezogen, ADR 0007); später die Tagesmail |
| Stack | Symfony 7.4 (LTS), PostgreSQL, Docker Compose; UI mit Twig + Symfony UX/Turbo |
| Hosting | Eigener VPS (netcup VPS Lite 1: x86, 4 GB RAM, Debian 13), öffentlich per HTTPS unter der eigenen Domain `jobfinder-mk.de` (bei netcup, statt einer deSEC-Subdomain, #71). Lokal das Dev-Setup (`compose.yaml`), auf dem VPS ein Produktions-Image (`compose.prod.yaml`) mit Caddy für Let's Encrypt. Nach jedem Merge auf `main` geht der neue Stand automatisch online ([ADR 0004](adr/0004-automatisches-deployment-nach-merge.md)) |
| Quellen | BA, Arbeitnow, Job-Alert-Mails (IMAP), manuell; Adzuna zuletzt und nur, wenn es sich lohnt |
| Bewertung | Ein LLM-Call pro Treffer gegen das Kandidatenprofil ([ADR 0001](adr/0001-score-gegen-kandidatenprofil.md)); Anthropic-API mit Claude Haiku 5.5 als Standard, per `LLM_MODELL` austauschbar ([ADR 0005](adr/0005-bewertung-ueber-die-anthropic-api.md)); jeder Call mit dem eigenen API-Key des Jobsuchenden ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)); Tageslimit pro Jobsuchendem (eigener Wert, sonst `LLM_TAGESLIMIT`, Standard 300) plus Ausgabenlimit in der eigenen Anthropic-Console; Qualität im Alltag beobachten |
| Filtern | Nur Quellfelder, Abfrageparameter und Textmuster, kein LLM ([ADR 0002](adr/0002-kein-llm-vor-den-harten-filtern.md)) |
| Unbekannte Werte | Schließen nie aus (Gehalt, Arbeitsmodell, Branche, Vermittlerstelle). Ausnahme: Außerhalb des Umkreises lässt nur „remote“ durch, bei „nur remote“ auch „Homeoffice möglich“ ([ADR 0003](adr/0003-ortskriterium-unbekannt-nur-im-umkreis.md)) |
| Stellen-Identität | Firma + Titel; mehrere Orte pro Stelle; manuell trennbar (global nur durch einen Admin, für sich durch jeden Jobsuchenden, § 4.4 Punkt 3); Wiederveröffentlichung: gleiche Firma + Titel innerhalb von 90 Tagen |
| Nicht mehr ausgeschrieben | BA: wöchentlicher Voll-Abgleich ohne Datumsgrenze |
| Keywords | Treffen auch mitten im Wort, ohne Groß/klein; Mehrwort = Phrase; keine Synonyme. Ausschluss-Keywords genauso, aber nur im Titel |
| Entfernung | Vom Wohnort zum nächstgelegenen Ort der Stelle; der Umkreis eines Suchprofils gilt um den Wohnort. Geocoding per Nominatim (gecacht, max. 1 Anfrage/s) |
| Gehalt | Jahresbrutto Vollzeit. Filter nur mit eindeutiger Quellangabe (BA: strukturierte Vergütungsfelder, Stundenlohn hochgerechnet; Adzuna: nur wenn nicht geschätzt). Gehalt aus dem Text nur zur Anzeige |
| Lebenslauf | Als Text oder PDF-Upload (Textextraktion mit `smalot/pdfparser`) |
| Bewerbungsstand | Frei wechselbar, jeder Wechsel im Verlauf |
| Neue Bewertung | Jeder neue Treffer wird automatisch einmal bewertet, fehlende Bewertungen holt der Scheduler stündlich nach. Neu bewertet wird nur manuell per Button, auch nach einer Änderung am Kandidatenprofil |
| Stelle hinzufügen | Per Text oder URL, das LLM füllt vor; Abruf der URL abgesichert gegen Anfragen ins interne Netz. Die Stelle läuft durch die normale Zuordnung. Die manuelle Anzeige gehört dem Jobsuchenden, der sie hinzugefügt hat; andere sichten die Stelle nur über Anzeigen anderer Quellen (ADR 0007) |
| Tagesmail | Neue Treffer seit der letzten Mail; jeder Treffer höchstens einmal |
| Backups | Wöchentlicher `pg_dump`, die letzten 4 werden behalten; zusätzlich verschlüsselt (rclone crypt) in Google Drive |
| Überwachung | Statusseite nur für Admins, mit Auslastung (ADR 0007); jeder Jobsuchende sieht seine eigenen LLM-Calls und Quellenläufe in den Einstellungen; zusätzlich pingt der Heartbeat healthchecks.io, das bei Ausfall eine Mail schickt |
| Code-Namen | Domänenbegriffe aus `CONTEXT.md` als Klassen- und Tabellennamen (Regeln in `CLAUDE.md`) |

## 3. Pipeline

```
 Scheduler
    │
    ▼
 1. Einsammeln      BA (Suche + Details), Arbeitnow (Feed), IMAP (Alert-Mails),
    │                manuell (URL/Text → LLM füllt Firma/Titel/Ort vor, Jobsuchender bestätigt)
    ▼
 2. Normalisieren   Quellformat → gemeinsames Schema; Gehalt → Jahresbrutto VZ;
    │                Orte ohne Koordinaten → Geocoding
    ▼
 3. Zuordnen        Anzeige einer Stelle zuordnen (Fingerprint Firma+Titel, 90 Tage)
    │                oder neue Stelle anlegen; Orte ergänzen
    ▼
 4. Sichten         pro Jobsuchendem: harte Kriterien aller Suchprofile, ohne LLM
    │                → Sichtung mit Filtergründen; bestanden = Treffer
    ▼
 5. Bewerten        nur neue Treffer: ein LLM-Call → Score, Begründung,
    │                Angaben aus dem Text (Gehalt, Arbeitsmodell, Tech-Stack, Seniority);
    │                stündlich Nachholen fehlender Bewertungen
    ▼
 6. Tagesmail       Treffer, die noch in keiner Tagesmail waren, sortiert nach Score
```

Alle Schritte laufen asynchron über Symfony Messenger, jeder als eigene Message mit automatischen Wiederholungen (3×, danach Failure-Transport). Der Scheduler führt nichts selbst aus, sondern reicht fällige Aufgaben an den Worker weiter; ein Heartbeat alle 5 Minuten zeigt auf der Statusseite, dass beide laufen.

**Sichten nach dem Zuordnen:** Jede Stelle, die eine Zuordnung neu angelegt oder geändert hat, wird für alle Jobsuchenden mit aktiven Suchprofilen gesichtet, als eigene Message; ausgenommen sind Konten in der Löschfrist (§ 4.1) und Stellen, deren aktive Anzeigen für den Jobsuchenden alle manuelle Anzeigen anderer sind; sie sind für ihn nicht mehr ausgeschrieben und bekommen keine neue Sichtung (§ 4.5, B4). Geändert heißt: eine Anzeige zugeordnet, einen Ort oder eine bisher unbekannte Angabe ergänzt oder die Stelle wieder ausgeschrieben; nur wieder gesehen zu werden zählt nicht. „Wieder ausgeschrieben“ gilt je Jobsuchendem nach den Anzeigen, die er sehen darf (§ 4.4 Punkt 4): Eine neue manuelle Anzeige macht eine Stelle nur für ihren Ersteller wieder ausgeschrieben. Das Verschwinden einer Anzeige zählt nicht als Änderung, auch nicht das der letzten aktiven Anzeige einer anderen Quelle, während eine manuelle Anzeige aktiv bleibt (vom PO am 11.12.2026 entschieden, § 8, B1). Für andere ist die Stelle dann nicht mehr ausgeschrieben wie jede andere: Ihre bestehenden Sichtungen und Treffer bei „Neu“ bleiben, Treffer ab „Interessant“ werden beim nächsten neuen Sichten neu berechnet (vom PO am 11.12.2026 entschieden, § 8, B4; § 4.5). Es gelten die Regeln fürs neue Sichten (§ 4.5); eine wiederholte Message ändert nichts mehr.

**Bewerten und Nachholen:** Wird eine Sichtung zum Treffer (Sichten nach dem Zuordnen, neues Sichten, „trotzdem aufnehmen“, manuelle Anzeige) und hat sie noch keine Bewertung, wird sie als eigene Message bewertet. Ein Treffer, der schon eine Bewertung hat, wird dabei nicht erneut bewertet, auch wenn er zwischendurch keiner war. Einmal pro Stunde holt der Scheduler Treffer ohne Bewertung nach, älteste zuerst, solange das Tageslimit des Jobsuchenden reicht (§ 4.6). So werden die Treffer bewertet, die am Limit oder an einem Fehler hängen geblieben sind. Automatisch bewertet und nachgeholt werden nur Treffer von Jobsuchenden mit gültigem API-Key, die nach dem Hinterlegen dieses Keys entstanden sind ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md), K7); Treffer der übrigen werden übersprungen und halten das Nachholen nicht auf. Treffer bei „Verworfen“ und „Absage“ werden weder bewertet noch nachgeholt. Die Message zum Bewerten bewertet nur, wenn der Treffer dann noch keine Bewertung hat; eine wiederholte erzeugt also keine zweite. Bei erreichtem Tageslimit, aufgebrauchtem Guthaben oder ohne gültigen API-Key endet sie ohne Fehler. Die Messages tragen nur IDs, nie den Key; der Worker liest ihn erst unmittelbar vor dem Call aus dem Jobsuchenden. Ein vorübergehender Fehler des Anbieters (keine Verbindung, Ratenlimit, Serverfehler) wird wie jeder Fehler wiederholt (3×, danach Failure-Transport), eine ungültige oder unbrauchbare Antwort nicht. Beim Nachholen gilt dasselbe für jeden Treffer: Es geht einen Treffer nach dem anderen durch, jeden als eigenen Schritt, sodass ein Treffer, der ohne Bewertung bleibt, die übrigen nicht aufhält. Umgesetzt in `BewertungAnstossen`, `TrefferBewertenMessageHandler` und `BewertungenNachholenMessageHandler`.

**Neues Sichten** bei Änderungen an Suchprofilen (anlegen, ändern, (de)aktivieren, löschen) und am Wohnort (Label oder Koordinaten): für alle Stellen, die für den Jobsuchenden noch ausgeschrieben sind (§ 4.4 Punkt 4), plus alle Treffer ab „Interessant“, als eigene Message pro Änderung. Stellen, deren aktive Anzeigen für ihn alle manuelle Anzeigen anderer sind, sind für ihn nicht mehr ausgeschrieben; sie bekommen keine neue Sichtung, und ihre bestehenden Sichtungen bleiben bis auf die Treffer ab „Interessant“ unberührt (§ 4.5, B4). Die Message trägt nur den Jobsuchenden; gesichtet wird mit dem Stand bei der Verarbeitung, deshalb ergeben mehrere Änderungen kurz hintereinander in jeder Reihenfolge denselben Endstand. Neue Treffer werden danach bewertet.

**Container:** `app` (PHP-FPM + Nginx), `worker` (Messenger-Consumer), `scheduler`, `db` (PostgreSQL), Volume für Backups; in Produktion zusätzlich `caddy` (HTTPS, § 4.10). Alle Mails (Bestätigung, Passwort zurücksetzen, Löschung, später die Tagesmail) gehen als Message über den Worker per Gmail SMTP mit App-Passwort.

**Konten in der Löschfrist** (§ 4.1) ruhen: Für sie entstehen keine BA-Abfragen und keine LLM-Calls (E5), auch nicht beim Nachholen, und kein Sichten (laut #139).

## 4. Module im Detail

### 4.1 Zugang & Einstellungen

Der Jobfinder ist eine **offene Beta** ([ADR 0007](adr/0007-offene-beta.md)): Jeder, der den Link findet, kann sich registrieren, solange der Admin-Schalter offen ist. Obergrenzen pro Konto (Suchprofile, Keywords, Calls) und eine Höchstzahl an Konten gibt es nicht; ob der Server die Last trägt, zeigt die Auslastung auf der Statusseite (§ 4.7).

- **Registrierung** per E-Mail + Passwort. Der **erste registrierte Nutzer wird Admin**. Danach schließt sich die Registrierung automatisch; der Admin öffnet sie für die Beta mit dem Schalter.
- **Bestätigung:** Nach der Registrierung ist man nicht angemeldet, sondern bekommt eine Mail mit einem Bestätigungslink (zufälliges Token, nur gehasht gespeichert, 48 Stunden gültig, nur einmal nutzbar). Erst mit dem Klick ist das Konto **bestätigt** und die Anmeldung möglich. Wer sich mit einem unbestätigten Konto und richtigem Passwort anmelden will, bekommt einen Hinweis und „Mail erneut senden“ (gedrosselt); mit falschem Passwort kommt dieselbe Meldung wie bei falschen Zugangsdaten. Registriert sich jemand erneut mit einer unbestätigten Adresse, bekommt sie eine neue Mail; bei einer schon bestätigten Adresse ist die Antwort dieselbe wie bei einer neuen, ohne zu verraten, dass es das Konto gibt. Es gilt das Passwort aus der Registrierung, deren Link geklickt wird. Jede neue Registrierung und „Mail erneut senden“ machen ältere Bestätigungslinks ungültig. Restrisiko: Klickt jemand den Link aus einer Registrierung, die ein anderer mit seiner Adresse angelegt hat, gilt das Passwort des anderen, bis der Inhaber der Adresse es über „Passwort vergessen“ zurücksetzt; danach sind die Sitzungen des anderen ungültig (#138). Das Restrisiko ist akzeptiert (vom PO am 11.12.2026 entschieden, § 8, B3). „Richtig“ heißt beim Hinweis auf ein unbestätigtes Konto: das Passwort des neuesten gültigen Bestätigungslinks (`KontoLink.passwort_hash`). „Mail erneut senden“ übernimmt dessen Hash in den neuen Link. `Jobsuchender.passwort` wird erst mit dem Klick auf den Link gesetzt; eine erneute Registrierung ändert es also nicht, sondern ergibt nur einen neuen Link mit ihrem Passwort (vom PO am 11.12.2026 entschieden, § 8; betrifft #137). Registrierungen werden pro IP gedrosselt. Konten von vor der Beta gelten als bestätigt. Ein Konto, das nie bestätigt wird, löscht ein täglicher Task erst, wenn 7 Tage seit der Registrierung um sind **und** kein Bestätigungslink mehr gültig ist; die Adresse ist danach wieder frei (vom PO am 11.12.2026 entschieden, § 8; betrifft #137). Wer sich etwa an Tag 6 erneut registriert oder „Mail erneut senden“ nutzt, verliert Konto und Link also nicht vor dem Ablauf dieses Links. (E2; Einzelheiten laut #137, § 8)
- **Setup-Token:** Ist in der Server-Konfiguration ein Setup-Token gesetzt (`REGISTRIERUNG_SETUP_TOKEN`), verlangt die erste Registrierung dieses Token. So kann auf einer frischen öffentlichen Instanz niemand dem Betreiber zuvorkommen. Fehlversuche mit falschem Token werden gedrosselt: höchstens 5 pro Minute je IP. Ab dem zweiten Nutzer spielt das Token keine Rolle mehr. Ohne Token (lokal) bleibt alles wie oben. Das **erste Konto** einer frischen Instanz (der künftige Admin) gilt ohne Bestätigungsmail als bestätigt, mit Setup-Token, falls eines gesetzt ist; so kommt der Betreiber auch ohne eingerichteten Mailversand in die Anmeldung (vom PO am 11.12.2026 entschieden, § 8). Ab dem zweiten Konto braucht jedes die Bestätigungsmail. Lokal fängt ein Mail-Catcher im Dev-Setup die Mails ab, so lässt sich auch dort bestätigen (#137: „Im Browser mit einem lokalen Mail-Catcher durchgeklickt“).
- **Admin-Schalter „Registrierung offen/zu“** in den Einstellungen. Ist sie zu, zeigt die Registrierungsseite nur einen Hinweis.
- **Passwort vergessen:** Der Link „Passwort vergessen?“ auf der Anmeldeseite fragt nach der Adresse und schickt einen Link per Mail (zufälliges Token, nur gehasht gespeichert, 1 Stunde gültig, nur einmal nutzbar; ein neuer Link macht ältere ungültig). Die Antwort auf der Seite ist immer dieselbe, egal ob es das Konto gibt. Anfragen werden pro Adresse und pro IP gedrosselt. Nach dem Zurücksetzen werden bestehende Sitzungen des Kontos ungültig. Der Konsolenbefehl `jobfinder:passwort-zuruecksetzen <email>` bleibt für den Betreiber. (E3; Einzelheiten laut #138, § 8)
- **Mails** (Bestätigung, Passwort zurücksetzen, Löschung) gehen über den Worker per Gmail SMTP mit App-Passwort (§ 2, § 4.10).
- **Datenschutzerklärung** unter `/datenschutz`, öffentlich (vom PO am 09.12.2026 freigegeben, #107). Google verlangt den Link für den Zustimmungsbildschirm des OAuth-Clients der Drive-Backups (§ 4.9). Sie nennt Verantwortlichen, Zweck, verarbeitete Daten, Empfänger und Dienste, die Nutzung von Google Drive (nur Scope `drive.file`, „Limited Use“), Speicherdauer, Rechte der Betroffenen und den Stand. Zur Bewertung beschreibt sie nur den Ablauf (ADR 0006, Q1): Lebenslauf, Prioritäten und Stelle gehen nur an Anthropic, wenn der Jobsuchende einen eigenen API-Key hinterlegt hat, und zwar über sein eigenes Anthropic-Konto; der Key wird verschlüsselt gespeichert. Beim Vorausfüllen einer manuellen Anzeige (§ 4.3) geht ebenso der eingefügte Anzeigentext an Anthropic (#92). Eine rechtliche Bewertung steht nicht darin (§ 7). Für die offene Beta ergänzt der PO (#144): Registrierung mit Bestätigungsmail, Mailversand über Google, Löschfrist von 7 Tagen, Daten in Backups bis zu deren Rotation, manuelle Anzeigen privat, Statusseite nur für den Betreiber. Name, Anschrift und E-Mail des Verantwortlichen kommen aus der Konfiguration (§ 4.10); fehlt ein Wert, steht dort „noch nicht hinterlegt“. Jede Seite verlinkt sie im Fuß.
- **Passwort:** mindestens 12 Zeichen, sonst keine Regeln. Gilt für Registrierung, Reset und Ändern.
- **Anmeldung** per E-Mail (Groß/Kleinschreibung egal), nur mit bestätigtem Konto außerhalb der Löschfrist. Alle Seiten außer Anmeldung, Registrierung, Passwort vergessen, den Links aus den Mails und Datenschutzerklärung (`/datenschutz`) erfordern eine Anmeldung. Fehlversuche werden gedrosselt: höchstens 5 pro Minute je E-Mail und IP.
- **Einstellungen** für jeden Jobsuchenden ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)), jeweils nur für ihn selbst; jede Änderung ist ein POST mit CSRF-Token (ungültig → 403):
  - **API-Key:** eingeben (Passwortfeld, nie vorbelegt), ersetzen und löschen. Vor dem Speichern prüft der Jobfinder den Key bei Anthropic (§ 4.6); lehnt Anthropic ab oder ist nicht erreichbar, wird nichts gespeichert. Höchstens 5 Prüfungen pro Stunde je Jobsuchendem, danach ein Hinweis statt einer Prüfung. Angezeigt werden nur „hinterlegt am …“ und die letzten 4 Zeichen, nie der Key. Ohne `LLM_KEY_SCHLUESSEL` (§ 4.10) lässt sich kein Key speichern und die Seite sagt es; lässt sich ein gespeicherter Key nicht entschlüsseln, bittet die Seite, ihn neu einzugeben. Weist Anthropic einen Key ab, zeigt die Seite das mit dem Zeitpunkt.
  - **Tageslimit:** eigene Zahl der LLM-Calls pro Kalendertag, ganze Zahl ab 0 (0 = keine Calls), leer = Standard `LLM_TAGESLIMIT`, ohne Obergrenze; mit Hinweis auf das Ausgabenlimit in der Anthropic-Console.
  - **Übersicht zum eigenen Konto** (statt der Statusseite, die nur Admins sehen, § 4.7): Zustand des API-Keys (hinterlegt, fehlt, ungültig), eigenes Tageslimit und eigene Calls heute, eigene Calls und Tokens heute und in den letzten 30 Tagen je Zweck mit Modell, dazu die letzten Quellenläufe der Abfragen aus den eigenen aktiven Suchprofilen (Quelle, Art, Suchbegriff, gestartet, abgerufen, neu, vollständig, Fehler). Weil gleiche Abfragen mehrerer Jobsuchender zusammengelegt werden (§ 4.3), gelten die Zahlen pro Abfrage; das sagt ein Hinweis. Verbrauch und Abfragen anderer Jobsuchender erscheinen nicht. (E4; Einzelheiten laut #135, § 8)
  - **Passwort ändern** mit altem und neuem Passwort.
  - **Konto löschen** mit Passwort und Rückfrage. Mit dem Löschantrag werden **alle Sitzungen des Kontos ungültig**, auch die auf anderen Geräten, wie beim Passwort-Reset (vom PO am 11.12.2026 entschieden, § 8; betrifft #139). Man ist also abgemeldet und bekommt eine Mail mit dem Datum der endgültigen Löschung und einem Link „Löschung abbrechen“ (nur gehasht gespeichert, bis zum Löschtermin gültig). In der **Löschfrist** von 7 Tagen ruht das Konto: keine Anmeldung (mit Hinweis auf die Mail), keine BA-Abfragen aus seinen Suchprofilen, kein Sichten und keine LLM-Calls. Den Hinweis auf die Mail gibt es nur nach richtigem Passwort; mit falschem Passwort kommt dieselbe Meldung wie bei falschen Zugangsdaten, wie bei B3 (vom PO am 11.12.2026 entschieden, § 8; betrifft #139). So verrät der Hinweis niemandem ohne Passwort, dass es das Konto gibt und es gerade gelöscht wird. Der Link bricht die Löschung ab, danach ist alles wie vorher. Ein täglicher Task im Scheduler löscht fällige Konten endgültig: Kandidatenprofil mit Lebenslauf, Suchprofile, Sichtungen mit Verlauf und Bewertungen, API-Key, LLM-Verbrauch, die manuellen Anzeigen des Kontos und alle Links. Dazu entfernt sie die Einträge in `QuellenLauf` und `AbfrageAnzeige`, deren Abfrage (`abfrage_schluessel`) nur aus Suchprofilen dieses Kontos stammt, denn Suchbegriff, Wohnort und Umkreis darin sind Suchdaten des Kontos; Abfragen, die auch Suchprofile anderer Konten ergeben, bleiben samt ihren Einträgen (vom PO am 11.12.2026 entschieden, § 8; betrifft #139). Stellen und die Anzeigen anderer Quellen bleiben. Hat eine Stelle danach keine aktive Anzeige mehr (etwa weil sie nur aus manuellen Anzeigen des Kontos bestand), liefert keine Quelle mehr eine Anzeige zu ihr: Sie ist ab der endgültigen Löschung **nicht mehr ausgeschrieben** (§ 4.4 Punkt 4), mit den Regeln für solche Stellen (§ 4.5). Laufen die Abfragen einer BA-Anzeige wegen der Löschfrist oder der Löschung alle nicht mehr, gilt sie beim nächsten Voll-Abgleich als verschwunden (§ 4.3; Umsetzung #159). Der letzte Admin kann sein Konto nicht löschen. In Backups bleiben die Daten bis zu deren Rotation (§ 4.9). (E5; Einzelheiten, darunter kein Sichten in der Löschfrist und der letzte Admin, laut #139, § 8)

### 4.2 Kandidatenprofil & Suchprofile

**Kandidatenprofil:** Lebenslauf als Text, alternativ PDF-Upload (Text wird mit `smalot/pdfparser` extrahiert, ersetzt nach Bestätigung den Lebenslauf und bleibt editierbar; die Datei selbst wird nicht gespeichert, gescannte PDFs ohne Text werden abgelehnt, kein OCR), Prioritäten als Freitext, Wohnort (per Nominatim geocodiert).

**Suchprofil:** Name, aktiv ja/nein, Keywords und Ausschluss-Keywords, Umkreis um den Wohnort, Remote-Modus (`egal` / `nur remote` / `remote oder hybrid`), Mindestgehalt, Vermittlerstellen ausschließen ja/nein, ausgeschlossene Firmen und Branchen. Ein Suchprofil hat keinen eigenen Ort: Mittelpunkt ist immer der Wohnort aus dem Kandidatenprofil. Ein Umkreis > 0 km ist Pflicht, außer bei `nur remote` (dort gibt es keinen). Mindestens ein Keyword, Mindestgehalt ≥ 0 (leer = keins). Fehlt der Wohnort oder wurde er nicht gefunden, fragen alle Profile deutschlandweit ab und das Ortskriterium entfällt; die Seite Suchprofile weist darauf hin.

**Testlauf:** Zeigt live für ein (auch ungespeichertes) Suchprofil, welche bekannten Stellen durchkämen und woran die anderen scheitern. Geprüft werden alle Stellen, die für den Jobsuchenden noch ausgeschrieben sind (§ 4.4 Punkt 4) und die er sichten darf (§ 4.5, nicht die, deren aktive Anzeigen alle manuelle Anzeigen anderer sind), mit derselben Prüflogik wie beim Sichten; gespeichert wird nichts. Das Ergebnis nennt die Zahl der durchkommenden Stellen mit einer begrenzten Liste (Titel, Firma, Entfernung) und die Filtergründe der übrigen, gruppiert nach Kriterium mit Anzahl und Beispielen.

### 4.3 Quellen

**Bundesagentur für Arbeit**
- **Abfragen:** eine pro (Suchprofil, Keyword) über die v6-Suche mit `was`, `wo` (Wohnort aus dem Kandidatenprofil), `umkreis` (aus dem Suchprofil), `angebotsart=1`. Schließt das Profil Vermittler aus, kommt `zeitarbeit=false&pav=false` dazu. Einen Homeoffice-Filter gibt es nicht (`arbeitszeit=ho` liefert keine Treffer mehr, siehe `docs/quellen.md`). Profile mit `nur remote` fragen deshalb deutschlandweit ab, ohne `wo`/`umkreis`, und es greift das Seitenlimit; alle anderen Remote-Modi fragen mit Wohnort und Umkreis ab, ohne gefundenen Wohnort ebenfalls deutschlandweit. Identische Abfragen mehrerer Profile werden zusammengelegt. Suchprofile von Konten in der Löschfrist ergeben keine Abfragen (§ 4.1, E5); eine zusammengelegte Abfrage läuft weiter, solange sie auch aus dem Suchprofil eines anderen Kontos stammt.
- **Regulärer Lauf** (alle 3–4 h, Standard 4 h über `BA_LAUF_INTERVALL`, in festem Takt ab 00:30 Uhr, also 00:30, 04:30, 08:30 … und in der Sommerzeit eine Stunde später; sofort per `app:ba:lauf`, das verschiebt den Takt nicht; der feste Takt ist vom PO am 11.12.2026 entschieden, PR #150): `veroeffentlichtseit` = Kalendertage seit dem letzten erfolgreichen regulären Lauf **derselben Abfrage** + 1; erfolgreich ist ein abgeschlossener Lauf ohne Fehler, auch wenn er wegen Seitenlimit oder 10.000er-Grenze unvollständig war. Hatte eine Abfrage noch keinen erfolgreichen Lauf, gilt ein Startwert (`BA_VEROEFFENTLICHTSEIT_START`, Standard 14). Jede Abfrage läuft als eigene Message (Suche, dann Details/Normalisieren/Zuordnen) mit eigenem `QuellenLauf`; scheitert eine endgültig, wird ihr Lauf mit Fehler abgeschlossen, die anderen laufen weiter. Es wird geblättert, bis eine Seite leer ist, alle Treffer (`maxErgebnisse`) da sind oder ein Seitenlimit (konfigurierbar) erreicht ist. Unvollständig ist eine Abfrage, wenn das Seitenlimit oder die 10.000er-Grenze der BA greift oder ein Fehler (HTTP-Status, Timeout, kaputte Antwort) das Blättern abbricht; die bis dahin gelesenen Anzeigen bleiben. Umgesetzt in `BaAbfragen` (Abfragen bauen), `BaSuche` (Blättern) und `BaLauf` (Ablauf und Quellenläufe).
- **Voll-Abgleich** (wöchentlich, Standard Samstag 03:00 über `BA_VOLL_ABGLEICH_ZEITPLAN`, mindestens eine Stunde Abstand zum Backup; sofort per `app:ba:voll-abgleich`): jede Abfrage ohne Datumsgrenze, mit eigenem Seitenlimit (`BA_VOLL_ABGLEICH_SEITENLIMIT`, Standard 100 Seiten, also bis zur 10.000er-Grenze), sonst wie der reguläre Lauf: eigene Message und eigener `QuellenLauf` (Art „voll-abgleich“) pro Abfrage, neue Anzeigen bekommen Details und werden zugeordnet. Jede gefundene Anzeige bekommt `zuletzt_gesehen` aktualisiert. Anzeigen einer Abfrage, die dabei nicht mehr auftauchen, gelten als verschwunden, **aber nur, wenn der Abgleich dieser Abfrage vollständig war** (kein Seitenlimit erreicht, kein Fehler). Sonst bleibt alles unverändert, und der Lauf wird als unvollständig protokolliert. Zu einer Abfrage gehört eine Anzeige, wenn ein regulärer Lauf oder Voll-Abgleich dieser Abfrage (gleicher `abfrage_schluessel`) sie gefunden hat (`AbfrageAnzeige`). **Anzeigen, deren Abfragen alle nicht mehr laufen, gelten beim Voll-Abgleich ebenfalls als verschwunden** (vom PO am 11.12.2026 entschieden, § 8; bis dahin verschwanden sie nicht). Nicht mehr laufen die Abfragen aus gelöschten oder geänderten Suchprofilen und die, die nur aus Suchprofilen von Konten in der Löschfrist (während der Frist) oder von endgültig gelöschten Konten (danach) stammen; weil nur aktive Suchprofile Abfragen ergeben (`BaAbfragen`), folgt aus der Regel dasselbe für deaktivierte Suchprofile. Eine zusammengelegte Abfrage, die noch aus einem anderen Suchprofil stammt, läuft weiter; für ihre Anzeigen gilt die Regel oben (nur bei vollständigem Abgleich). Manuelle Anzeigen gehören zu keiner Abfrage und verschwinden nie von selbst (unten). **Im Code noch nicht umgesetzt:** Bisher verschwinden solche Anzeigen nicht. Die Umsetzung übernimmt #159 in M3d (vom PO am 11.12.2026 so entschieden, § 8): für gelöschte, geänderte und deaktivierte Suchprofile und, sobald #139 Suchprofile von Konten in der Löschfrist von den Abfragen ausnimmt, ohne weitere Änderung auch für diese und für endgültig gelöschte Konten (`PROGRESS.md`, „Bekannte Lücken“). Hat irgendein Lauf eine Anzeige seit dem Start des Voll-Abgleichs gesehen, verschwindet sie auch nicht. Der `QuellenLauf` zählt die verschwundenen Anzeigen. Die BA liefert pro Abfrage höchstens 10.000 Anzeigen; meldet die erste Seite mehr Treffer (`maxErgebnisse`), wird die Abfrage für den Voll-Abgleich in Teilabfragen zerlegt: eine pro Wert der ersten Facette aus `befristung`, `berufsfeld`, die mindestens zwei Werte mit Treffern hat (Wert als zusätzlicher Parameter). Ist eine Teilabfrage selbst noch zu groß, wird sie nach der nächsten Facette zerlegt; geht das nicht, wird sie wie bisher bis zur 10.000er-Grenze gelesen und die Abfrage bleibt unvollständig. Vollständig ist die Abfrage nur, wenn jede Teilabfrage vollständig war und die Trefferzahlen der Teilabfragen zusammen `maxErgebnisse` erreichen. Anzeigen aus Teilabfragen gehören zur ursprünglichen Abfrage (gleicher `abfrage_schluessel`), der `QuellenLauf` zählt die Teilabfragen. Der reguläre Lauf teilt nicht auf. Umgesetzt in `BaAufteilung`.
- **Suchergebnis:** Titel, Firma, alle Orte mit Koordinaten (`stellenlokationen[]`), Vergütung und Homeoffice-Angaben stehen schon in der Suche.
- **Details:** Für jede *neue* Anzeige (Referenznummer noch nicht als BA-Anzeige gespeichert) gibt es einen Detail-Abruf (v4) für Beschreibung, Vermittler-Flags und alle Orte (die Suche mit `wo` liefert nur die Orte in der Nähe). Bekannte Anzeigen werden nur aus der Suche normalisiert. Die Abrufe laufen über dieselbe Drossel wie die Suche, weil keine Rate-Limits dokumentiert sind. Liefern die Details einen Fehler (z. B. 404, weil die Anzeige nicht mehr existiert), wird die Anzeige übersprungen und gezählt. Die URL ist `externeURL`, sonst der Link zur Anzeige in der BA-Jobbörse; das Veröffentlichungsdatum ist die erste Veröffentlichung. Umgesetzt in `BaDetails` (Abruf) und `BaNormalisierung` (Mapping).
- **Gehalt:** aus den strukturierten Feldern, kein Regex. `JAHRESGEHALT` → Spanne (`gehaltsspanneVon/Bis`) oder Festgehalt. `STUNDENLOHN` → × 40 h × 52 Wochen aufs Jahr hochgerechnet und als „hochgerechnet“ gekennzeichnet. `KEINE_ANGABEN`, fehlende oder nicht positive Beträge, eine unbekannte `verguetungsangabe` oder `artDerVerguetung` und eine verkehrte Spanne → unbekannt. Beträge werden auf ganze Euro gerundet. Umgesetzt in `BaGehalt`, jeder Fall aus `verguetung.json` ist ein Testfall.
- **Arbeitsmodell:** `homeofficemoeglich: true` → „Homeoffice möglich“, sonst unbekannt.
- **Vermittlerstelle:** Zusätzlich zur Abfrage gilt eine Anzeige als Vermittlerstelle, wenn die Details `istArbeitnehmerUeberlassung` oder `istPrivateArbeitsvermittlung` auf `true` setzen. Sind beide `false`, ist sie keine; sonst (Flags fehlen ganz oder teilweise) ist es unbekannt.
- **Branche:** liefert die BA nicht; bei BA-Anzeigen ist sie unbekannt und schließt nicht aus.

**Arbeitnow**
- Feed ohne Filter: neueste Seiten holen, lokal filtern. Abbruch, sobald eine Seite nur bekannte `slug`s enthält, oder beim Seitenlimit.
- `remote: true` → Arbeitsmodell „remote“. Ort per Geocoding. Gehalt nur aus dem Text (Anzeige).
- **Intervall:** 2× täglich

**Job-Alert-Mails (IMAP)**
- Eigenes Postfach (eine neue Gmail-Adresse nur für Job-Alerts), ein Parser pro Anbieter (StepStone, LinkedIn, Indeed). Meist gibt es nur Titel, Firma, Ort, Snippet und Link, deshalb bekommt die Bewertung `konfidenz: niedrig`.
- Mails, die sich nicht parsen lassen, landen in einer Liste „unverarbeitet“.
- **Intervall:** alle 30 min

**Manuell** (Seite „Stelle hinzufügen“)
- **Text:** Der Jobsuchende fügt den Text einer Anzeige ein. Das LLM füllt Firma, Titel, Orte und Beschreibung vor (eigener Prompt, Zweck „vorausfüllen“, zählt ins Tageslimit), der Jobsuchende bestätigt oder korrigiert; Firma und Titel sind Pflicht, ein Link zur Anzeige ist optional. Ist das Tageslimit erreicht oder scheitert der Call, kommt das Formular leer, mit dem Text als Beschreibung. Ohne gültigen API-Key ist „Vorausfüllen“ aus, mit Hinweis und Link zu den Einstellungen; das Formular lässt sich immer von Hand ausfüllen. Orte stehen je einer pro Zeile als „PLZ Ort“ oder nur der Ort (höchstens 10), der Link nur mit `http`/`https`; der eingefügte Text darf höchstens 50.000 Zeichen lang sein. Umgesetzt in `Vorausfuellen` (Prompt `prompts/vorausfuellen.md`) und `StelleHinzufuegen` (#92). (Ausnahme in ADR 0002 vermerkt.)
- **URL:** Der Server ruft die Seite einmal ab, macht aus dem HTML lesbaren Text und füllt daraus vor wie beim Text; die URL wird Link der Anzeige. Weil der Server dabei eine beliebige fremde Adresse abruft, ist der Abruf abgesichert: nur `http`/`https`, nie an private, lokale oder Link-local-Adressen (auch nicht nach DNS-Auflösung oder Weiterleitung), höchstens 2 MB und 10 s. Scheitert der Abruf oder kommt kaum Text (z. B. Seite nur mit JavaScript), sagt die Seite das und bietet das Einfügen als Text an. Erst kommt „per Text“, danach „per URL“ (eigene Tickets).
- **Zuordnung:** Nach dem Bestätigen entsteht eine Anzeige mit Quelle „manuell“, die wie jede andere zugeordnet wird (§ 4.4, Fingerprint Firma + Titel); die Orte werden geocodiert. Gibt es dieselbe Stelle schon, z. B. aus der BA, hängt die Anzeige dort an. Die Sichtung des Jobsuchenden wird dauerhaft Treffer bei „Neu“, wie bei „trotzdem aufnehmen“, und wird bewertet; ein Treffer ab „Interessant“ behält seinen Stand.
- **Privat** ([ADR 0007](adr/0007-offene-beta.md), E6): Eine manuelle Anzeige gehört dem Jobsuchenden, der sie hinzugefügt hat („hinzugefügt von“), und nur er sieht sie. Für alle anderen Jobsuchenden gilt das Sichten nach dem Zuordnen wie bei jeder Zuordnung (§ 3), aber nur, wenn die Stelle mindestens eine Anzeige einer anderen Quelle hat (§ 4.5); dann sehen sie die Stelle, wenn ihre eigenen Suchprofile sie durchlassen, und in Trefferliste und Detailansicht nur die Anzeigen der anderen Quellen. Kommt dieselbe Stelle später über die BA, gilt sie also für alle. Das gilt für manuelle Anzeigen per Text und per URL. Umgesetzt mit #140: `Anzeige::hinzugefuegtVon`, die Angaben an der Anzeige (§ 4.4, § 5) und `Stelle::fuer()`, die Stelle, wie ein Jobsuchender sie sieht. Bei einer Angabe „PLZ Ort“ wird die PLZ abgetrennt, damit der Ort mit demselben Ort aus einer anderen Quelle übereinstimmt (§ 4.4). Die externe ID einer manuellen Anzeige ist zufällig; jedes Bestätigen ergibt eine eigene Anzeige. **Manuelle Anzeigen von vor der offenen Beta** haben keinen Ersteller gespeichert; die Migration setzt „hinzugefügt von“ bei allen auf das erste Admin-Konto. Sie sind damit für andere privat (E6), es gelten für sie dieselben Regeln wie für jede manuelle Anzeige, und sie werden mit diesem Konto gelöscht (E5) (vom PO am 11.12.2026 entschieden, § 8; umgesetzt in der Migration von #140). Firma, Titel und Beschreibung übernimmt die Migration aus den bestätigten Angaben der Anzeige. Hatte eine Stelle bis dahin nur manuelle Anzeigen, werden auch ihre Orte und ihre Beschreibung privat, und sie ist für andere nicht mehr ausgeschrieben. Hatte sie auch Anzeigen der BA, entscheiden die gespeicherten Rohdaten der Anzeigen: Ein Ort, den eine manuelle Anzeige nennt und keine BA-Anzeige der Stelle, wird privat; ist die Beschreibung der Stelle die einer manuellen Anzeige und trägt keine BA-Anzeige denselben Text, wird sie privat, und die Stelle bekommt die Beschreibung der ersten BA-Anzeige, die eine hat. Was die BA selbst nennt, bleibt für alle. Kam die manuelle Anzeige zuerst, setzt die Migration Firma und Titel der Stelle auf die der ersten Anzeige einer anderen Quelle. Wie die Migration mit „zuletzt gesehen“ solcher Stellen umgeht, hängt an der offenen Frage zum 90-Tage-Fenster (§ 4.4 Punkt 2). Gibt es kein Admin-Konto, bleiben die Anzeigen ohne Jobsuchenden, und niemand sieht sie.
- Eine manuelle Anzeige verschwindet nie von selbst, weil es keinen Abgleich gibt. Die Stelle bleibt für ihren Ersteller also ausgeschrieben (für andere zählt sie nicht, § 4.4 Punkt 4), bis eine spätere Funktion das ändert (nicht in M4) oder die Anzeige mit dem Konto ihres Jobsuchenden endgültig gelöscht wird (§ 4.1).

**Adzuna (zuletzt, M5)**
- Erst nachdem BA, Arbeitnow und Mails laufen: Prüfen, wie viele Stellen Adzuna zusätzlich bringt. Lohnt es sich, wird es eingebunden, mit festem Tagesbudget an Calls, gleichmäßig auf die aktiven Suchprofile verteilt. Geschätzte Gehälter (`salary_is_predicted = 1`) werden verworfen. Weil nur ein Ausschnitt der Beschreibung vorliegt, gilt `konfidenz: niedrig`.

Jeder Lauf wird als `QuellenLauf` protokolliert.

### 4.4 Zuordnen (Stelle ↔ Anzeige)

1. Gleiche Quelle + externe ID → bestehende Anzeige aktualisieren
2. Sonst: Fingerprint = normalisierte Firma (ohne Rechtsform) + normalisierter Titel (ohne „(m/w/d)“, Gendersternchen, Klammerzusätze). Der Ort gehört **nicht** dazu.
   - Es gibt eine Stelle mit diesem Fingerprint, die zuletzt vor ≤ 90 Tagen gesehen wurde → Anzeige zuordnen, Orte ergänzen
   - **Offen, wartet auf den PO (Frage in PR #162, noch nicht entschieden):** ob und für wen eine manuelle Anzeige ins 90-Tage-Fenster zählt. Bis #140 zählte jede Anzeige „zuletzt gesehen“ der Stelle weiter; eine private manuelle Anzeige hielte eine Stelle damit für alle im Fenster ([ADR 0007](adr/0007-offene-beta.md), E6). Der Stand in PR #162 ist ein Vorschlag und keine entschiedene Regel: Für alle zählen nur Anzeigen anderer Quellen als „manuell“, für die manuelle Anzeige eines Jobsuchenden zusätzlich seine eigenen manuellen Anzeigen an der Stelle, und eine Stelle, die nur manuelle Anzeigen hat, zählt ab ihrem Anlegen 90 Tage
   - Sonst neue Stelle anlegen
3. **Trennen:** „ist eigene Stelle“ in der Detailansicht → die Anzeige bekommt eine eigene Stelle und eine Trennregel, damit sie beim nächsten Abruf nicht wieder verschmilzt. „Eigene Stelle“ meint nur dieses Ergebnis des Trennens; eine manuelle Anzeige (§ 4.3) ist keine eigene Stelle, sondern hängt wie jede Anzeige an einer Stelle (vom PO am 11.12.2026 entschieden, § 8). **Global trennt nur ein Admin** ([ADR 0007](adr/0007-offene-beta.md)): Weil Stellen für alle gelten, würde sonst jeder Jobsuchende in der offenen Beta gemeinsame Stellen für alle ändern. Ein Jobsuchender **trennt eine Stelle für sich**: Das wirkt nur in seinen eigenen Ansichten, und zugleich schlägt er dem Admin vor, global zu trennen. Der Admin trennt dann global oder lehnt den Vorschlag ab (vom PO am 11.12.2026 entschieden, § 8; Umsetzung mit dem Trennen in M5, das auch festlegt, wie das Trennen für sich gespeichert wird und wo der Admin die Vorschläge sieht)
4. Liefert keine Quelle mehr eine Anzeige zur Stelle (bei der BA festgestellt durch den Voll-Abgleich) → **nicht mehr ausgeschrieben** (Zeitpunkt merken, nichts löschen). Taucht später wieder eine Anzeige auf, wird die Markierung entfernt. Ob eine Stelle ausgeschrieben ist, gilt **je Jobsuchendem** nur nach den aktiven Anzeigen, die er sehen darf: für andere nach den Anzeigen anderer Quellen, für den Ersteller einer manuellen Anzeige auch nach seinen manuellen Anzeigen (vom PO am 11.12.2026 entschieden, § 8, B2). Eine fremde manuelle Anzeige hält eine Stelle für andere also nicht ausgeschrieben und macht sie für sie nicht wieder ausgeschrieben. Das gilt auch für „wieder ausgeschrieben“ (§ 3), das neue Sichten, den Testlauf und die Trefferliste. Gespeichert wird es so (#140): `nicht_mehr_ausgeschrieben_seit` an der Stelle richtet sich nur nach den Anzeigen anderer Quellen als „manuell“ und gilt damit für alle; eine Stelle, die nur manuelle Anzeigen hat, trägt den Zeitpunkt von Anfang an. Für einen Jobsuchenden mit einer eigenen aktiven manuellen Anzeige an der Stelle ist sie trotzdem ausgeschrieben; das wird bei jeder Abfrage aus seinen Anzeigen berechnet und nicht gespeichert. Manuelle Anzeigen verschwinden nie von selbst (§ 4.3); löscht die endgültige Löschung eines Kontos die letzten aktiven Anzeigen einer Stelle, ist sie ab diesem Zeitpunkt nicht mehr ausgeschrieben (§ 4.1).

Die Zuordnung bekommt Anzeigen im gemeinsamen Schema (`NormalisierteAnzeige`) und kennt keine Quelle. Das gilt auch für manuelle Anzeigen, die privat sind (§ 4.3, ADR 0007): Das Zuordnen über den Fingerprint bleibt (laut #140), sie hängen also an derselben Stelle wie die Anzeigen anderer Quellen. **Angaben aus manuellen Anzeigen** (Orte, Beschreibung, Gehalt, Arbeitsmodell, Vermittlerstelle, als erste Anzeige auch Firma und Titel) gelten nur für den Jobsuchenden, der die Anzeige hinzugefügt hat, nicht für andere (vom PO am 11.12.2026 entschieden, § 8). Für andere Jobsuchende besteht die Stelle nur aus den Angaben der Anzeigen anderer Quellen. Gespeichert wird das getrennt nach Herkunft (#140): Die Felder der Stelle und ihre Orte ohne Anzeige kommen nur aus Anzeigen anderer Quellen und gelten für alle. Eine manuelle Anzeige trägt Firma, Titel und Beschreibung selbst (`Anzeige.firma`, `titel`, `beschreibung`), und ihre Orte hängen an ihr (`StellenOrt.anzeige_id`). Was ein Jobsuchender sieht, berechnet `Stelle::fuer()` aus beidem (`Stellenansicht`); damit arbeiten Sichten, Testlauf, Bewertung und alle Ansichten. Branche, Arbeitsmodell, Gehalt und Vermittlerstelle trägt eine manuelle Anzeige bisher nicht (das Formular fragt sie nicht ab); sie gelten deshalb für alle gleich. Hat eine Stelle bisher nur manuelle Anzeigen, stehen in ihren Feldern Firma und Titel der ersten davon, weil der Fingerprint sie braucht; kein anderer Jobsuchender bekommt für eine solche Stelle eine Sichtung (§ 4.5), und die erste Anzeige einer anderen Quelle ersetzt sie. Wer eine Stelle sichtet und welche Anzeigen er sieht, regeln § 4.5 und § 4.7, nicht die Zuordnung. Ein Ort ist schon da, wenn Label (ohne Groß/Kleinschreibung und überzähligen Leerraum) und PLZ übereinstimmen; fehlt die PLZ auf einer Seite, entscheidet das Label. Die folgenden Regeln gelten deshalb getrennt: für alle Jobsuchenden über die Anzeigen anderer Quellen, für den Ersteller einer manuellen Anzeige über diese Anzeigen und seine eigenen manuellen Anzeigen. Bei einer bestehenden Stelle werden nur unbekannte Angaben (Beschreibung, Branche, Arbeitsmodell, Gehalt, Vermittlerstelle) aus der Anzeige gefüllt, bekannte bleiben (für den Ersteller einer manuellen Anzeige bleibt deshalb deren Beschreibung, wenn die Stelle ihre erst später aus einer anderen Quelle bekommt; dafür merkt die Stelle in `beschreibung_seit`, seit wann sie ihre hat); nur „Vermittlerstelle: ja“ setzt sich immer durch, aus einer manuellen Anzeige aber nur für ihren Ersteller. Orte aus einer manuellen Anzeige ergänzt die Zuordnung ebenso nur für ihren Ersteller. Firma und Titel kommen von der ersten Anzeige, für andere Jobsuchende also von der ersten Anzeige einer anderen Quelle, und ändern sich danach durch die Zuordnung nie. Gibt es mehrere passende Stellen, gewinnt die zuletzt gesehene. Eine Anzeige, die ihre Quelle nicht mehr liefert, bekommt `verschwunden_seit`; hat die Stelle danach keine aktive Anzeige mehr, die der Jobsuchende sehen darf, ist sie für ihn nicht mehr ausgeschrieben (Punkt 4). Beide Zeitpunkte bleiben beim ersten Verschwinden stehen.

Die Normalisierungsregeln werden mit echten Beispielpaaren aus den Quellen getestet (z. B. „Muster GmbH“ bei der BA vs. „Muster“ bei Arbeitnow). Die genauen Regeln stehen in `PROGRESS.md` (Entscheidungen aus #9) und als Testfälle in `tests/Service/Zuordnung/NormalisierungTest.php`. Normalisierte Firma, normalisierter Titel und Fingerprint (SHA-256) werden an der Stelle gespeichert und bei jeder Änderung von Firma oder Titel neu berechnet.

### 4.5 Sichten (harte Kriterien, ohne LLM)

Pro Jobsuchendem und Stelle gibt es höchstens eine Sichtung. Treffer = **alle** Kriterien **mindestens eines** aktiven Suchprofils erfüllt:

| Kriterium | Regel |
|---|---|
| Ort | Gemessen wird die Luftlinie vom Wohnort zum nächstgelegenen Ort der Stelle mit Koordinaten, in ganzen km; die Grenze gehört zum Umkreis. Was durchkommt, hängt vom Remote-Modus ab (siehe unten, [ADR 0003](adr/0003-ortskriterium-unbekannt-nur-im-umkreis.md)). |
| Keywords | Mindestens ein Keyword trifft Titel oder Beschreibung, auch mitten im Wort, ohne Groß/klein, Mehrwort als Phrase. Kein Ausschluss-Keyword im Titel (gleiche Regel). |
| Gehalt | Nur ausschließen, wenn ein von der Quelle angegebenes Gehalt unter dem Minimum liegt. Bei einer Spanne zählt der obere Wert. Ein hochgerechneter Stundenlohn zählt. |
| Vermittlerstelle | Nur bei „Vermittlerstellen ausschließen“. Schließt aus, wenn die Stelle als Vermittlerstelle gekennzeichnet ist (BA: Abfrage und Vermittler-Flags der Details) oder ein Textmuster in Beschreibung oder Firma trifft. Unbekannt lässt durch. |
| Firmen/Branchen | Ausschlusslisten. Ist die Branche unbekannt, wird durchgelassen. |

**Ortskriterium nach Remote-Modus**

| Remote-Modus | im Umkreis | außerhalb des Umkreises |
|---|---|---|
| `egal` | alles | nur „remote“ |
| `remote oder hybrid` | alles außer „vor Ort“ | nur „remote“ |
| `nur remote` | – (kein Umkreis) | „remote“ und „Homeoffice möglich“ |

- Ohne Wohnort mit Koordinaten entfällt das Ortskriterium bei `egal` und `remote oder hybrid`; `nur remote` gilt weiter.
- Hat kein Ort der Stelle Koordinaten, ist die Entfernung unbekannt und die Stelle gilt als im Umkreis; die Filtergründe vermerken „Ort ohne Koordinaten“. Orte ohne Koordinaten werden ab M5 (Arbeitnow) beim Normalisieren geocodiert.

**Vermittler-Textmuster:** eine globale Liste in `config/vermittler_textmuster.yaml`, Startwerte: „im Auftrag unseres Kunden“, „für unseren Kunden“, „Personaldienstleister“, „Personaldienstleistung“, „Arbeitnehmerüberlassung“, „ANÜ“, „Zeitarbeit“, „Personalvermittlung“, „Direktvermittlung“. Ein Muster trifft am Wortanfang (davor Textanfang oder ein Zeichen, das weder Buchstabe noch Ziffer ist; danach darf das Wort weitergehen), ohne Groß/klein, Mehrwort als Phrase. Geprüft wird beim Sichten, nicht beim Zuordnen; eine geänderte Liste wirkt beim nächsten neuen Sichten.

Gespeichert werden: Treffer ja/nein, bestandene Suchprofile, Filtergründe pro gescheitertem Profil, Entfernung vom Wohnort.

**Welche Stellen ein Jobsuchender sichtet** ([ADR 0007](adr/0007-offene-beta.md), E5, E6; Einzelheiten laut #139 und #140, § 8)
- Wer eine manuelle Anzeige hinzugefügt hat, sichtet ihre Stelle wie bisher. Andere Jobsuchende sichten eine Stelle mit einer manuellen Anzeige nur, wenn sie mindestens eine Anzeige einer anderen Quelle als „manuell“ hat (E6). Dabei zählen nur **aktive** Anzeigen (ohne `verschwunden_seit`): Sind alle aktiven Anzeigen einer Stelle manuelle Anzeigen anderer (mindestens eine), ist sie für den Jobsuchenden **nicht mehr ausgeschrieben** wie jede andere (§ 4.4 Punkt 4, B2) und er bekommt für sie **keine neue Sichtung**, weder beim Sichten nach dem Zuordnen noch beim neuen Sichten (§ 3). Das gilt auch, wenn die letzte Anzeige einer anderen Quelle verschwindet, während eine manuelle Anzeige aktiv bleibt: „Dann sichten andere die Stelle nicht mehr“ (§ 8) heißt „keine neue Sichtung“ (vom PO am 11.12.2026 entschieden, § 8, B4).
- Für bestehende Sichtungen solcher Stellen bei anderen gelten die Regeln für nicht mehr ausgeschriebene Stellen (nächster Punkt): Sie bleiben, Treffer bei „Neu“ ebenso, Treffer ab „Interessant“ werden beim neuen Sichten neu berechnet (vom PO am 11.12.2026 entschieden, § 8, B4; ersetzt den Wortlaut aus #140 „bestehende Sichtungen … werden beim nächsten Sichten entfernt“ und die Antwort zu B1 „fällt beim nächsten neuen Sichten weg“). So kann niemand an einer weggefallenen Sichtung erkennen, dass jemand die Stelle eingetragen hat. Ein solcher Treffer zeigt die fremden manuellen Anzeigen nicht (E6). Das Verschwinden der letzten Anzeige einer anderen Quelle zählt nicht als Änderung der Stelle (§ 3, B1).
- Eine Stelle ganz ohne aktive Anzeige, etwa eine normal abgelaufene BA-Stelle oder eine Stelle, deren manuelle Anzeigen mit einem Konto gelöscht wurden (§ 4.1), ist für alle **nicht mehr ausgeschrieben** (§ 4.4 Punkt 4). Für sie wie für Stellen, die nach den beiden Punkten oben für einen Jobsuchenden nicht mehr ausgeschrieben sind, gelten dieselben Regeln: keine neue Sichtung, beim neuen Sichten nur als Treffer ab „Interessant“ neu berechnet (§ 3), bestehende Sichtungen und Treffer bei „Neu“ bleiben, und die Trefferliste blendet sie bei „Neu“ und „Interessant“ standardmäßig aus (§ 4.7).
- Andere Jobsuchende sichten die Stelle nur mit den Angaben aus Anzeigen anderer Quellen (Orte für die Entfernung, Titel und Beschreibung für die Keywords, Gehalt, Arbeitsmodell, Vermittlerstelle); Angaben aus fremden manuellen Anzeigen zählen für sie nicht (§ 4.4).
- Für Konten in der Löschfrist wird nicht gesichtet (§ 4.1; laut #139).
- Dieselbe Regel gilt für den Testlauf (§ 4.2; laut #140).

**Regeln beim neuen Sichten**
- Ein Treffer im Stand **Neu** kann wieder zur bloßen Sichtung werden. Stand und Verlauf bleiben gespeichert; wird die Sichtung wieder Treffer, steht sie wieder auf **Neu**.
- Ein Treffer ab **Interessant** oder ein manuell aufgenommener bleibt Treffer. Die UI zeigt dann „erfüllt Suchprofile nicht mehr“.
- **Manuell aufnehmen:** Eine gescheiterte Sichtung wird per „trotzdem aufnehmen“ dauerhaft Treffer.

**Bewerbungsstand:** Ein neuer Treffer, auch ein manuell aufgenommener, startet bei **Neu**; das ist der erste Eintrag im Verlauf. Jeder Wechsel kommt in den Verlauf. Einen Verwerfgrund gibt es nur beim Wechsel auf **Verworfen**, er ist optional. Notizen sind ein Freitextfeld ohne Verlauf.

### 4.6 Bewerten (LLM, nur für Treffer)

Input: Kandidatenprofil + Stelle (Titel, Firma, Orte, Beschreibung, Quellfelder).
Output (JSON):
```json
{
  "score": 78,
  "begruendung": "Symfony/Shopware-Erfahrung direkt gefragt, hybrid. Abzug: 5 Jahre Berufserfahrung gefordert.",
  "pro": ["Symfony", "Hybrid", "Produktunternehmen"],
  "contra": ["5 Jahre Erfahrung gefordert"],
  "konfidenz": "hoch",
  "aus_text": {
    "gehalt_min": 55000, "gehalt_max": 65000,
    "arbeitsmodell": "hybrid",
    "tech_stack": ["Symfony", "Vue.js", "Docker"],
    "seniority": "mid"
  }
}
```
- Feste Bewertungsrubrik im Prompt `prompts/bewertung.md` (fachlicher Fit, Erfahrungslevel, Prioritäten)
- Die Eingabe enthält Lebenslauf, Prioritäten, Titel, Firma, Orte, Beschreibung, Arbeitsmodell und Gehalt der Quelle sowie die Quellen, nichts aus den Suchprofilen ([ADR 0001](adr/0001-score-gegen-kandidatenprofil.md))
- `konfidenz` ist `niedrig`, `mittel` oder `hoch`; `niedrig`, wenn nur ein Ausschnitt vorliegt (Alert-Mails, Adzuna)
- `aus_text` wird **nur angezeigt** („aus Text“), nie gefiltert. Alle Angaben darin sind optional; `arbeitsmodell` nimmt die Werte aus dem Glossar, „unbekannt“ gilt als keine Angabe
- **Prüfung der Antwort:** Score ganzzahlig 0–100, Begründung nicht leer, Pro/Contra als Listen, Konfidenz aus der Liste, Gehalt aus dem Text ganze Euro über 0 (min ≤ max), keine unbekannten Felder. Eine ungültige Antwort speichert keine Bewertung und wird geloggt (ohne die Antwort selbst); der Call zählt trotzdem für Tageslimit und Verbrauch
- `app:bewerten --email=… [--sichtung=…] [--anzahl=…] [--zeigen]` bewertet Treffer ohne Bewertung von Hand, älteste zuerst, und hört bei erreichtem Tageslimit auf; `--email` ist Pflicht, ein Bewerten für alle Jobsuchenden auf einmal gibt es nicht (ADR 0006, Q2)
- **Wann bewertet wird:** Jeder neue Treffer automatisch einmal, fehlende Bewertungen holt der Scheduler stündlich nach (§ 3). Treffer bei „Verworfen“ und „Absage“ werden nicht bewertet. Ohne Kandidatenprofil oder mit leerem Lebenslauf wird nicht bewertet, es findet kein Call statt.
- **Neu bewerten** nur per Button: pro Treffer in der Detailansicht oder „alle offenen neu bewerten“. Offen heißt Bewerbungsstand **Neu** oder **Interessant**. Vor dem Start nennt eine Rückfrage die Anzahl und das restliche Tageslimit; was über das Limit geht, wird am nächsten Tag nachgeholt. Bewertungen werden versioniert (Modell + Prompt-Version) und nie überschrieben; aktuell ist die neueste. Ohne Kandidatenprofil (oder mit leerem Lebenslauf) und ohne gültigen eigenen API-Key sind beide Buttons aus, mit Hinweis (ohne gültigen Key mit Link zu den Einstellungen); bei „Verworfen“ und „Absage“ auch „Neu bewerten“ in der Detailansicht. Ein POST am Button vorbei wird dann abgelehnt und schickt nichts an den Worker.
- **Ältere Treffer bewerten** (ADR 0006, K7, Q4): eigener Knopf „ältere Treffer bewerten“ in der Trefferliste, getrennt von „alle offenen neu bewerten“. Er nimmt die Treffer bei **Neu** oder **Interessant** ohne Bewertung, die nicht nach dem Hinterlegen des aktuellen API-Keys zum Treffer wurden, also genau die, die das automatische Bewerten und Nachholen auslässt. Sichtbar ist er nur mit gültigem Key und wenn es solche Treffer gibt; ein Hinweis darüber nennt ihre Zahl. Vor dem Start nennt eine Rückfrage die Anzahl und das restliche eigene Tageslimit; was über das Limit geht, wird am nächsten Tag nachgeholt. Ohne Kandidatenprofil oder ohne gültigen Key ist der Knopf in der Rückfrage aus, ein POST wird abgelehnt.
- **Geändertes Kandidatenprofil:** Bewertungen veralten, wenn sich Lebenslauf oder Prioritäten ändern. Es wird trotzdem nicht automatisch neu bewertet. Die Trefferliste zeigt dann einen Hinweis „Kandidatenprofil seit X Bewertungen geändert“ mit dem Button „alle offenen neu bewerten“. X zählt die offenen Treffer (Neu, Interessant), deren aktuelle Bewertung älter ist als die letzte Änderung an Lebenslauf oder Prioritäten; ist X 0 oder hat der Jobsuchende keinen gültigen API-Key, fehlt der Hinweis. Speichern ohne Änderung an Lebenslauf und Prioritäten (z. B. nur der Wohnort) ändert nichts.
- **Anbieter und Modell** ([ADR 0005](adr/0005-bewertung-ueber-die-anthropic-api.md)): Anthropic-API über das offizielle PHP-SDK `anthropic-ai/sdk`, hinter einem eigenen Interface; dazu `nyholm/psr7` als PSR-7-Implementierung für den HTTP-Client von Symfony, den das SDK nutzt (vom PO am 10.12.2026 freigegeben). Standard ist Claude Haiku 5.5 (`claude-haiku-5-5`), austauschbar über `LLM_MODELL` (z. B. `claude-sonnet-5-5`). Die Antwort kommt als strukturierte Ausgabe mit JSON-Schema. Kosten mit Haiku 5.5 grob 0,08 Cent pro Bewertung (Listenpreis Nov. 2026).
- **Eigener API-Key** ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)): Jeder Jobsuchende hinterlegt in den Einstellungen (§ 4.1) seinen eigenen Anthropic-API-Key; er wirkt nur für ihn, einen globalen Key gibt es nicht (auch nicht für den Admin). Ohne eigenen Key findet für ihn kein Call statt, ebenso nicht in der Löschfrist seines Kontos (§ 4.1, ADR 0007). Jeder Call geht mit dem Key des Jobsuchenden raus, für den er stattfindet; entschlüsselt wird er erst unmittelbar vor dem Call. Lässt er sich nicht entschlüsseln (z. B. nach einer Wiederherstellung mit anderem `LLM_KEY_SCHLUESSEL`), gilt er als „neu eingeben“: kein Call, kein Fehler, Hinweis wie bei einem ungültigen Key. Der Key steht nur verschlüsselt in der Datenbank (`sodium_crypto_secretbox` mit dem Server-Schlüssel `LLM_KEY_SCHLUESSEL`, jedes Speichern mit neuer Nonce), dazu „hinterlegt am“ und „ungültig seit“. Vor dem Speichern prüft ein kostenloser Abruf der Modellliste (`GET /v1/models`, kein Token-Verbrauch, zählt nicht ins Tageslimit) den Key. Meldet Anthropic später 401 oder 403, gilt der Key als ungültig (Zeitpunkt gespeichert): keine Calls mehr für diesen Jobsuchenden, bis er einen neuen hinterlegt, Hinweis in Trefferliste und Einstellungen; ein neu hinterlegter Key hebt das auf. Aufgebrauchtes Guthaben (HTTP 402 oder „credit balance is too low“) pausiert die Calls dieses Jobsuchenden wie das Tageslimit bis zum nächsten Kalendertag, dann wird es wieder versucht. Automatisch bewertet und nachgeholt werden nur Treffer, die nach dem Hinterlegen des aktuellen Keys entstanden sind; ältere Treffer ohne Bewertung bewertet der Jobsuchende per Knopf „ältere Treffer bewerten“. Wird der Key gelöscht oder ist er ungültig, bleiben vorhandene Bewertungen sichtbar, es kommen nur keine neuen hinzu. Bei Treffern ohne Bewertung steht dann statt „noch nicht bewertet“ in Trefferliste und Detailansicht „Bewertung aus: kein API-Key hinterlegt“ bzw. „Bewertung aus: API-Key ungültig“ (auch bei einem nicht entschlüsselbaren Key), mit Link zu den Einstellungen. Der Key steht in keiner Seite, keinem Log-Eintrag und keiner Fehlermeldung; das Log maskiert jedes Muster `sk-ant-…`. Das Modell bleibt global (`LLM_MODELL`).
- **Tageslimit:** pro Jobsuchendem, Calls pro Kalendertag (Europe/Berlin) für alle Zwecke zusammen (Bewerten, Vorausfüllen). Jeder stellt es in den Einstellungen selbst ein (ganze Zahl ab 0, ohne Obergrenze); ohne eigene Angabe gilt `LLM_TAGESLIMIT` (Standard 300). Ist es erreicht, findet kein Call statt; Treffer bleiben „noch nicht bewertet“ und werden am nächsten Tag nachgeholt, nichts geht verloren. Zweite Sicherung ist ein Ausgabenlimit, das jeder Jobsuchende in seiner Anthropic-Console setzt.
- **Verbrauch:** Jeder Call wird als `LlmVerbrauch` (Jobsuchender, Zweck, Modell, Input- und Output-Tokens, Zeitpunkt) protokolliert, auch wenn die Antwort danach unbrauchbar ist (abgelehnt, abgeschnitten, kein JSON); kam gar keine Antwort (Netz- oder HTTP-Fehler), mit 0 Tokens. Jeder Jobsuchende sieht in seinen Einstellungen (§ 4.1) seine eigenen Calls und Tokens heute und in den letzten 30 Tagen (heute und die 29 Kalendertage davor) je Zweck, mit Limit und Modell; ohne Key „LLM nicht eingerichtet“. Die Statusseite zeigt dem Admin nur noch die Summen aller Jobsuchenden (ADR 0007, E4; laut #135). Eine Testanfrage (`app:llm:probe --email=…`) prüft die Anbindung.
- **Datenschutz:** Lebenslauf und Prioritäten gehen bei jeder Bewertung an Anthropic, und zwar nur mit hinterlegtem eigenem API-Key und über das eigene Anthropic-Konto des Jobsuchenden; ohne Key geht nichts an Anthropic. Den Rechtstext (Datenschutzerklärung, ob ein AVV nötig ist) klärt der PO selbst (§ 7).

### 4.7 Weboberfläche

1. **Trefferliste (Start):** Score · Titel · Firma · nächster Ort + Entfernung / Arbeitsmodell · Gehalt (Quelle bzw. „aus Text“) · Tech-Stack · Kurzbegründung · Datum · Quellen · Link
   - Sortierung: Standard Score absteigend, Treffer ohne Bewertung („noch nicht bewertet“) unten; umschaltbar auf „neueste zuerst“
   - Filter: Suchprofil, Bewerbungsstand (Standard: Neu), Mindest-Score (Treffer ohne Bewertung bleiben sichtbar), Arbeitsmodell, „nicht mehr ausgeschrieben“ einblenden
   - Schnellaktionen: Interessant · Verwerfen (optionaler Verwerfgrund)
   - Hinweis „Kandidatenprofil seit X Bewertungen geändert“ mit Button „alle offenen neu bewerten“ (§ 4.6)
   - Hinweis auf ältere Treffer ohne Bewertung mit Knopf „ältere Treffer bewerten“ (§ 4.6), nur mit gültigem API-Key
   - Ohne gültigen API-Key: „Bewertung aus: kein API-Key hinterlegt“ bzw. „Bewertung aus: API-Key ungültig“ statt „noch nicht bewertet“, mit Link zu den Einstellungen; vorhandene Bewertungen bleiben sichtbar
   - Nicht mehr ausgeschriebene Treffer im Stand Neu oder Interessant sind standardmäßig ausgeblendet. Ab „Beworben“ bleiben sie sichtbar.
   - Hat der Jobsuchende noch keinen einzigen Treffer, steht statt Filtern und Liste „Erste Schritte“: 1. Kandidatenprofil mit Wohnort und Lebenslauf, 2. Suchprofil anlegen (erledigt mit einem aktiven), 3. eigenen API-Key hinterlegen (optional, für Bewertungen), 4. auf den nächsten Abruf warten, mit dem Zeitpunkt des nächsten regulären BA-Laufs aus dem festen Takt des Schedulers (§ 4.3); ist der Heartbeat überfällig, steht statt des Zeitpunkts, dass Scheduler oder Worker gerade nicht laufen (vom PO am 11.12.2026 bestätigt, PR #150). Erledigte Schritte sind abgehakt, jeder hat einen Link; Schritt 4 führt zu den Suchprofilen, nicht zur Statusseite, die nur Admins sehen (E4). Mit Treffern, aber leerem Filterergebnis bleibt „Keine Treffer mit diesen Filtern.“
2. **Detailansicht:** Beschreibung (Markdown der Quelle formatiert wie auf deren Seite; fremdes HTML wird nicht ausgeführt, gespeichert und gesichtet wird der unveränderte Text), die Orte und Anzeigen, die der Jobsuchende sehen darf (§ 4.4, § 4.5, E6), Bewertung inkl. Pro/Contra (ohne Bewertung und ohne gültigen API-Key der Hinweis wie in der Trefferliste), Verlauf des Bewerbungsstands, Notizen, Buttons „Neu bewerten“ und „ist eigene Stelle“. „Ist eigene Stelle“ trennt die Stelle für den Jobsuchenden und schlägt dem Admin vor, global zu trennen; global trennt nur ein Admin (§ 4.4 Punkt 3, vom PO am 11.12.2026 entschieden, § 8). Der Stand ist frei wählbar.
3. **Sichtungen:** gescheiterte Sichtungen noch ausgeschriebener Stellen, neueste zuerst, mit Filtergründen pro Suchprofil, Aktion „trotzdem aufnehmen“
   - Filter: Suchprofil, an dem die Stelle gescheitert ist
4. **Stelle hinzufügen:** Text oder URL → vorausgefülltes Formular → bestätigen (§ 4.3); klappt der Abruf einer URL nicht, bietet die Seite das Einfügen als Text an
5. **Suchprofile** inkl. Testlauf · **Kandidatenprofil** · **Einstellungen** (eigener API-Key und Tageslimit, Übersicht zum eigenen Konto mit eigenen LLM-Calls und Quellenläufen, Passwort ändern, Konto löschen, Tagesmail, Funkstille-Tage; für Admins: Registrierung offen/zu; § 4.1) · **Status** nur für Admins, auch der Link in der Navigation (Quellenläufe aller Abfragen, Fehler, LLM-Verbrauch aller als Summen, letztes Backup, unverarbeitete Mails, laufende Version, Auslastung)

**Anzeigen in den Ansichten:** Trefferliste, Detailansicht und Sichtungen zeigen nur die Anzeigen, die der Jobsuchende sehen darf: seine eigenen manuellen Anzeigen und die Anzeigen anderer Quellen, nie die manuellen Anzeigen anderer (§ 4.5, ADR 0007, E6; für Trefferliste und Detailansicht laut #140). Ebenso zeigen sie die Angaben der Stelle aus fremden manuellen Anzeigen nicht (§ 4.4). Ob eine Stelle in Trefferliste, Detailansicht und Sichtungen als nicht mehr ausgeschrieben gilt (Markierung, Filter, Ausblenden), richtet sich nur nach den Anzeigen, die der Jobsuchende sehen darf (§ 4.4 Punkt 4; vom PO am 11.12.2026 entschieden, § 8, B2).

**Auslastung** auf der Statusseite (ADR 0007, E7): Statt Obergrenzen sieht der Admin, ob der Server überlastet ist oder sich Aufgaben aufstauen: wartende Messages je Transport und Alter der ältesten (Messages, die absichtlich bis zu einem späteren Zeitpunkt warten, z. B. am Tageslimit bis 00:00, getrennt und nicht als Stau), Laufzeit des letzten regulären BA-Laufs im Vergleich zum eingestellten Takt und des letzten Voll-Abgleichs, Zahl der Abfragen eines Laufs, Umfang (bestätigte Jobsuchende, aktive Suchprofile, **Stellen mit aktiver Anzeige**, serverweit gezählt: Stellen mit mindestens einer aktiven Anzeige gleich welcher Quelle), freier Speicherplatz des Backup-Volumes und Größe der Datenbank. Eine Ampel oben auf der Seite fasst das nach festen Schwellen zusammen (grün, gelb, rot). (Einzelheiten laut #136, § 8.) Umgesetzt mit #136; die Schwellen sind Konstanten im Code (kleine Entscheidung, `PROGRESS.md`): älteste wartende Message über 15 Minuten gelb, über 60 Minuten rot; regulärer BA-Lauf länger als der halbe Takt gelb, länger als der ganze Takt rot; Heartbeat überfällig rot; weniger als 5 GB frei auf dem Backup-Volume gelb, weniger als 2 GB rot. Als wartend zählt nur, was noch kein Worker geholt hat; Messages in Arbeit stehen getrennt mit ihrer Dauer und sind kein Stau. Gezählt werden bis zur Bestätigung (#137) alle Jobsuchenden. Das Etikett „Stellen mit aktiver Anzeige“ ersetzt „noch ausgeschriebene Stellen“ aus #136, weil „nicht mehr ausgeschrieben“ im Glossar je Jobsuchendem gilt und unverändert bleibt (vom PO am 11.12.2026 entschieden, § 8).

**Funkstille:** Hinweis bei „Beworben“ ohne Änderung seit X Tagen (Einstellung), kein eigener Stand.

### 4.8 Tagesmail

Morgens zur eingestellten Uhrzeit. Enthält Treffer ohne `gemeldet_am`, die den Mindest-Score erreichen, max. ~15, sortiert nach Score. Danach wird `gemeldet_am` gesetzt, damit kein Treffer ein zweites Mal kommt. Gibt es nichts Neues, geht keine Mail raus.

### 4.9 Backups

Wöchentlicher `pg_dump` (komprimiertes Custom-Format) über den Scheduler (Standard Sonntag 03:00, einstellbar über `BACKUP_ZEITPLAN`) in ein eigenes Volume, Dateiname mit Datum und Uhrzeit. Die letzten 4 Dumps bleiben erhalten; ältere löscht erst ein erfolgreiches Backup, ein fehlgeschlagenes löscht nichts. Jeder Lauf wird als `BackupLauf` protokolliert. Die Statusseite zeigt das letzte Backup und markiert es deutlich, wenn es fehlgeschlagen oder älter als 8 Tage ist. Die Tabelle `sessions` (§ 4.10) kommt nur leer in die Dumps, auch in den Dump vor einem Deploy (`pg_dump --exclude-table-data=sessions`): Eine Session-ID ist bis zu 14 Tage eine gültige Anmeldung, ein Backup soll keine enthalten und eine Wiederherstellung keine alte Session wiederbeleben; nach einer Wiederherstellung sind alle abgemeldet (#141, vom PO am 11.12.2026 freigegeben). Sofort sichern mit `app:backup`, wiederherstellen mit `app:backup:wiederherstellen` (README). Das Wiederherstellen ersetzt den Inhalt der Datenbank: Es entfernt im Schema `public` auch, was nicht im Dump steht (etwa Tabellen aus Migrationen, die jünger sind als der Dump), nämlich Tabellen (auch partitionierte), Sichten (auch materialisierte), Sequenzen, Funktionen, Prozeduren, Aggregate, Typen (Enum, Domain, Range, Composite, Shell-Typ), Collations, Konvertierungen, Operatoren samt Klassen und Familien und die Objekte der Volltextsuche, dazu eigene Schemas und Erweiterungen (Fremdtabellen und eigene Basistypen sind im Entfernen vorgesehen, aber nicht per Test geprüft), und spielt danach den Dump ein, beides in einer Transaktion. Danach entspricht alles in den Schemas der Datenbank samt `doctrine_migration_versions` genau dem Dump, und `doctrine:migrations:migrate` läuft wieder durch; scheitert die Wiederherstellung, auch an einer beschädigten Datei, bleibt die Datenbank unverändert (#158). Grenze: Was in keinem Schema liegt (Event-Trigger, Publikationen, Subskriptionen, Foreign-Data-Wrapper und ihre Server, Sprachen, Casts, Transformationen, Zugriffsmethoden und Large Objects), wird nur ersetzt, wenn es im Dump steht. Ist so ein Objekt erst nach dem Dump entstanden, bleibt es stehen (außer es gehört zu einer Erweiterung oder hängt an einem entfernten Objekt); eine Migration, die es anlegt, scheitert nach dem Wiederherstellen eines älteren Dumps, bis es von Hand entfernt ist. Derzeit legt keine Migration so etwas an. Liegen die Dumps auf demselben Rechner, schützen sie vor Fehlbedienung, aber nicht vor Hardwareausfall. Externes Ziel ist Google Drive, zusätzlich zu den 4 Dumps im Volume: Nach jedem erfolgreichen Backup spiegelt rclone die Dumps in einen eigenen Drive-Ordner, in Drive bleiben wie lokal die letzten 4. Die Dumps enthalten Lebenslauf und Bewerbungsstände, deshalb sind Inhalt und Dateinamen mit rclone crypt verschlüsselt; Passwort und Salt stehen nur in der Server-Konfiguration und im Passwortmanager des Betreibers. Ohne sie sind die Drive-Backups unbrauchbar. Gespiegelt werden nur die wöchentlichen Dumps (nicht die vor einem Deploy); hochgeladen wird, was in Drive fehlt, danach löscht das Spiegeln in Drive alles außer den neuesten 4, ein leeres lokales Volume räumt Drive also nicht leer. Ein fehlgeschlagener Upload löscht nichts, weder lokal noch in Drive; das Ergebnis jedes Uploads steht am `BackupLauf` (`drive_hochgeladen` oder `drive_fehler`), ein Fehler rot auf der Statusseite mit dem Zeitpunkt des letzten erfolgreichen Uploads. Konfiguriert wird nur über `.env.local` (`BACKUP_DRIVE_*`, erzeugt vom Wizard `bin/wizard-drive.sh`); rclone meldet sich über einen eigenen OAuth-Client des Betreibers in Google Cloud an (Desktop-App, Zustimmungsbildschirm „In Produktion“), nicht über den geteilten Client von rclone (#99, vom PO am 09.12.2026 freigegeben); ohne Werte wird nicht hochgeladen und die Statusseite sagt „Google Drive nicht eingerichtet“. Zurückholen mit `app:backup:aus-drive` (README). Angebunden mit #65 (vom PO am 07.12.2026 freigegeben). Daten eines gelöschten Kontos (§ 4.1) bleiben in den Dumps, bis diese rotiert sind: bei den wöchentlichen Backups bis zu 4 Wochen (lokal und in Drive), bei den Dumps vor einem Deploy bis drei Deploys später; einzeln daraus entfernt werden sie nicht (ADR 0007).

### 4.10 Betrieb

- **Server:** netcup VPS Lite 1 (x86, 2 vCores, 4 GB RAM) mit Debian 13. Ein Wizard richtet ihn ein: Nutzer `deploy`, Anmeldung nur per SSH-Key, Firewall nur für 22/80/443, automatische Sicherheitsupdates, Swap, Docker. `deploy` hat kein eigenes Passwort und darf sudo ohne Passwort; als Mitglied der Gruppe `docker` ist er ohnehin root-gleich, der Zugang hängt allein am SSH-Key. Den Host-Key des Servers übernimmt der Wizard beim ersten Kontakt ungefragt (`StrictHostKeyChecking=accept-new`), danach prüft ssh ihn wie üblich. Die Datenbank auf dem Server startet leer.
- **Erreichbarkeit:** öffentlich per HTTPS unter der eigenen Domain `jobfinder-mk.de`, die DNS-Einträge (A und AAAA) liegen bei netcup (#71). Der VPS hat eine feste IP, deshalb reicht ein einmal gesetzter DNS-Eintrag. Caddy holt und erneuert das Zertifikat (Let's Encrypt) und leitet an `app` weiter; nur Caddy veröffentlicht Ports. Symfony übernimmt Client-IP, Schema und Host aus den `X-Forwarded-*`-Headern, aber nur von Adressen aus privaten Netzen (`TRUSTED_PROXIES`), also von Caddy; so stimmen https-URLs, sichere Cookies und die Drosselung je IP (Login, Setup-Token).
- **Produktions-Image:** Code, Abhängigkeiten ohne Dev-Pakete und kompilierte Assets im Image, `APP_ENV=prod`, kein eingebundener Projektordner. Die CI baut es und legt es bei jedem Push auf `main` in der GitHub Container Registry ab (Tag pro Commit).
- **Deployment** ([ADR 0004](adr/0004-automatisches-deployment-nach-merge.md)): Nach grüner CI auf `main` verbindet sich ein Workflow per SSH mit dem Server und ruft dort das Deploy-Skript auf: Dump vor dem Deploy (eigenes Namensmuster, die letzten 3 bleiben, zählt nicht zu den wöchentlichen Backups), Image ziehen (lädt schon während des Dumps), Migrations, `app`, `worker` und `scheduler` neu starten, Anmeldeseite prüfen (alle 0,5 s, höchstens 3 Minuten). Scheitert ein Schritt, bricht es ab und der Workflow ist rot. Die Statusseite zeigt den laufenden Image-Tag und Commit. Rollback: das Skript mit einem älteren Image-Tag aufrufen; Migrations laufen dabei nicht zurück, dafür gibt es den Dump vor dem Deploy.
- **Sessions** liegen in PostgreSQL (Tabelle `sessions`), damit eine Anmeldung ein Deployment übersteht (#141). Nach erfolgreicher Anmeldung läuft eine Session nach 14 Tagen ohne Anfrage ab; Sitzungen ohne Anmeldung, auch nach einem gescheiterten Anmeldeversuch (Weiterleitungsziel, letzter Benutzername), schon nach 24 Minuten ohne Anfrage (vom PO am 11.12.2026 entschieden, #141); jede Anfrage verlängert sie. Abgelaufene Sessions löscht ein stündlicher Task im Scheduler, auch wenn niemand die App aufruft; dazu die Garbage Collection von PHP (bei 1 von 100 Session-Starts). Beim Abmelden wird die Session sofort gelöscht. Das Session-Cookie entsteht schon vor der Anmeldung (etwa bei der Weiterleitung zur Anmeldung) und gilt bis zum Schließen des Browsers. Die Session enthält die Angaben des Jobsuchenden ohne Passwort und API-Key; sie gehört deshalb in die Datenschutzerklärung (§ 4.1, Speicherdauer) und nicht in die Backups (§ 4.9) (vom PO am 11.12.2026 freigegeben, #141; den Rechtstext prüft der PO in #144).
- **Zugangsdaten:** Alle Secrets der App (`APP_SECRET`, Datenbank, Setup-Token, Drive, Ping-URL, `LLM_KEY_SCHLUESSEL`, `MAILER_DSN` mit dem Gmail-App-Passwort) stehen nur in `.env.local` auf dem Server (Rechte 600). `LLM_KEY_SCHLUESSEL` (32 Byte, base64) verschlüsselt die eigenen API-Keys der Jobsuchenden in der Datenbank ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)); er ist unabhängig von `APP_SECRET`. Der Server-Wizard erzeugt ihn bei der Einrichtung, ergänzt ihn auf einem bestehenden Server, ohne einen vorhandenen zu überschreiben, und zeigt ihn dabei einmal mit dem Hinweis, ihn im Passwortmanager zu sichern; er liegt nicht im Backup. Geht er verloren, geben alle ihren Key neu ein. Einen Wechsel des Schlüssels gibt es nicht. Die API-Keys der Jobsuchenden stehen nicht in `.env.local`, sondern nur verschlüsselt in der Datenbank. Ebenso nur dort stehen Name, Anschrift und E-Mail des Verantwortlichen für die Datenschutzerklärung (`DATENSCHUTZ_NAME`, `DATENSCHUTZ_ANSCHRIFT`, `DATENSCHUTZ_EMAIL`), weil das Repo öffentlich ist; `.env` hat dafür leere Platzhalter. Die Check-ID der Ping-URL wird in jedem Log-Eintrag maskiert. GitHub kennt nur den SSH-Zugang für das Deployment.
- **Mailversand** ([ADR 0007](adr/0007-offene-beta.md), aus M6 vorgezogen): über Gmail SMTP mit App-Passwort (vom PO am 29.11.2026 entschieden, § 8; E2), als `MAILER_DSN` nur in `.env.local` (Platzhalter in `.env`), der Absender aus einer Umgebungsvariablen (#137). Mails gehen als Message über den Worker (#137). Ohne eingerichteten Versand kommen keine Bestätigungs-, Rücksetz- und Löschmails an, neue Konten lassen sich dann nicht bestätigen; nur das erste Konto einer frischen Instanz gilt ohne Mail als bestätigt (§ 4.1). Gmail begrenzt die Zahl der Mails pro Tag (§ 7).
- **Überwachung:** Die Statusseite bleibt die Übersicht, nur für Admins, mit der Auslastung (§ 4.7), an der der Admin erkennt, ob der Server überlastet ist oder sich Aufgaben aufstauen (E7). Zusätzlich pingt der Heartbeat (alle 5 Minuten) eine URL bei healthchecks.io; bleibt der Ping aus, schickt healthchecks.io eine Mail. Ohne Ping-URL wird nicht gepingt.
- **Aufgaben des Betreibers** (VPS bestellen, DNS, Drive-Zugang, healthchecks.io, Secrets) sind eigene Tickets mit Label `po`; mehrstufige Einrichtungen führt ein Wizard-Skript im Repo.

## 5. Datenmodell (Doctrine)

```
Jobsuchender     (id, email, passwort, ist_admin, wohnort_label, wohnort_lat, wohnort_lon,
                  api_key_verschluesselt, api_key_hinterlegt_am, api_key_ungueltig_seit, tageslimit,
                  tagesmail_aktiv, tagesmail_uhrzeit, tagesmail_min_score,
                  funkstille_tage, letzte_tagesmail_am, registriert_am,
                  bestaetigt_am, loeschung_beantragt_am)
                                              -- api_key_verschluesselt: eigener API-Key, nur verschlüsselt
                                              -- (ADR 0006); tageslimit null = Standard LLM_TAGESLIMIT;
                                              -- passwort erst mit dem Klick auf den Bestätigungslink
                                              -- gesetzt, beim ersten Konto mit der Registrierung
                                              -- (§ 4.1, PO 11.12.2026);
                                              -- bestaetigt_am null = unbestätigt (Konten von vor der
                                              -- Beta: per Migration bestätigt; das erste Konto ab der
                                              -- Registrierung; unbestätigt gelöscht, wenn 7 Tage seit
                                              -- registriert_am um sind und kein Bestätigungslink mehr
                                              -- gültig ist, PO 11.12.2026); loeschung_beantragt_am
                                              -- gesetzt = in der Löschfrist (alle Sitzungen mit dem
                                              -- Antrag ungültig), endgültig gelöscht 7 Tage
                                              -- danach (ADR 0007)

KontoLink        (id, jobsuchender_id, zweck, token_hash, passwort_hash, erstellt_am, gueltig_bis,
                  eingeloest_am)
                                              -- Link aus einer Mail; zweck: bestaetigen (48 h),
                                              -- passwort_zuruecksetzen (1 h), loeschung_abbrechen (bis
                                              -- zum Löschtermin); nur der Hash des Tokens, einmal
                                              -- einlösbar (ADR 0007); passwort_hash nur bei
                                              -- bestaetigen: Passwort der Registrierung, das mit dem
                                              -- Klick gilt (§ 4.1, B3); „richtig“ beim Anmelden mit
                                              -- unbestätigtem Konto ist der passwort_hash des neuesten
                                              -- gültigen Bestätigungslinks, „Mail erneut senden“
                                              -- übernimmt ihn (PO 11.12.2026, § 8)

Einstellung      (schluessel, wert)          -- u. a. registrierung_offen

Kandidatenprofil (id, jobsuchender_id, lebenslauf, prioritaeten, geaendert_am)

Suchprofil       (id, jobsuchender_id, name, aktiv, keywords[], ausschluss_keywords[],
                  umkreis_km, remote_modus,
                  mindestgehalt, vermittler_ausschliessen,
                  ausgeschlossene_firmen[], ausgeschlossene_branchen[], geaendert_am)

Stelle           (id, fingerprint, firma, titel, firma_normalisiert, titel_normalisiert,
                  beschreibung, beschreibung_seit, branche,
                  arbeitsmodell (Quelle), gehalt_min, gehalt_max (Quelle, eindeutig),
                  gehalt_hochgerechnet, ist_vermittlerstelle (Quelle), erstmals_gesehen, zuletzt_gesehen, nicht_mehr_ausgeschrieben_seit)
                                              -- Die Felder gelten für alle und kommen nur aus Anzeigen
                                              -- anderer Quellen als „manuell“; Firma, Titel und
                                              -- Angaben aus manuellen Anzeigen stehen an der Anzeige
                                              -- und gelten nur für deren Ersteller (§ 4.4, ADR 0007,
                                              -- #140). Solange eine Stelle nur manuelle Anzeigen hat,
                                              -- stehen hier Firma und Titel der ersten (Fingerprint).
                                              -- nicht_mehr_ausgeschrieben_seit richtet sich nur nach
                                              -- den Anzeigen anderer Quellen; für den Ersteller einer
                                              -- aktiven manuellen Anzeige ist die Stelle trotzdem
                                              -- ausgeschrieben (§ 4.4 Punkt 4, B2), berechnet in
                                              -- Stelle::fuer() und den Abfragen.
                                              -- zuletzt_gesehen: ob manuelle Anzeigen es weiterzählen,
                                              -- ist offen (90-Tage-Fenster, § 4.4 Punkt 2, Frage an
                                              -- den PO in PR #162). beschreibung_seit:
                                              -- seit wann die Stelle ihre Beschreibung hat (technisch,
                                              -- für die Reihenfolge in Stelle::fuer(), § 4.4)

StellenOrt       (id, stelle_id, anzeige_id, label, plz, lat, lon)
                                              -- anzeige_id: die manuelle Anzeige, aus der der Ort
                                              -- stammt; er gilt dann nur für deren Ersteller (§ 4.4)
                                              -- und wird mit ihr gelöscht. null = aus Anzeigen
                                              -- anderer Quellen, gilt für alle

Anzeige          (id, stelle_id, quelle, externe_id, url, rohdaten JSON,
                  veroeffentlicht_am, abgerufen_am,
                  zuletzt_gesehen, verschwunden_seit, getrennt, hinzugefuegt_von_id,
                  firma, titel, beschreibung)
                                              -- UNIQUE(quelle, externe_id); hinzugefuegt_von_id:
                                              -- Jobsuchender, nur bei Quelle „manuell“, sonst null;
                                              -- die Anzeige gehört ihm und wird mit seinem Konto
                                              -- gelöscht (ADR 0007); manuelle Anzeigen
                                              -- von vor der Beta: per Migration das erste
                                              -- Admin-Konto (§ 4.3, PO 11.12.2026);
                                              -- firma, titel, beschreibung: nur bei Quelle „manuell“,
                                              -- die Angaben der Anzeige, die nur für ihren Ersteller
                                              -- gelten (§ 4.4, #140); sonst null

Ortscache        (anfrage, lat, lon, abgefragt_am)   -- Nominatim-Cache

Drosselstand     (name, naechste_freigabe)   -- gemeinsamer Stand der Nominatim-Drossel über
                                              -- alle Prozesse; naechste_freigabe in Unix-Sekunden

Sichtung         (id, jobsuchender_id, stelle_id, ist_treffer, manuell_aufgenommen,
                  bestandene_suchprofile[], filtergruende JSON, entfernung_km,
                  gesichtet_am, treffer_seit, gemeldet_am,
                  bewerbungsstand, stand_geaendert_am, verwerfgrund, notizen)
                                              -- UNIQUE(jobsuchender_id, stelle_id); bestandene_suchprofile
                                              -- = IDs, filtergruende = pro gescheitertem Suchprofil
                                              -- ID, Name und Gründe; treffer_seit = seit wann (zuletzt)
                                              -- Treffer, null ohne Treffer

StandVerlauf     (id, sichtung_id, von, nach, am)   -- erster Eintrag eines Treffers: von = null

Bewertung        (id, sichtung_id, score, begruendung, pro[], contra[], konfidenz,
                  aus_text JSON, modell, prompt_version, erstellt_am)
                                              -- aktuell = neueste pro Sichtung

QuellenLauf      (id, quelle, art (regulär/voll-abgleich), abfrage, abfrage_schluessel, gestartet, beendet,
                  abgerufen, neu, aktualisiert, verschwunden, teilabfragen, vollstaendig, fehler)
                                              -- abfrage und abfrage_schluessel enthalten Suchbegriff,
                                              -- Wohnort und Umkreis; Einträge von Abfragen, die nur aus
                                              -- Suchprofilen eines Kontos stammen, löscht die endgültige
                                              -- Löschung dieses Kontos (§ 4.1, PO 11.12.2026)

AbfrageAnzeige   (id, abfrage_schluessel, anzeige_id, erstmals_gefunden, zuletzt_gefunden)
                                              -- UNIQUE(abfrage_schluessel, anzeige_id); welche Anzeigen
                                              -- ein Lauf der Abfrage gefunden hat (Voll-Abgleich);
                                              -- bei der endgültigen Löschung eines Kontos wie QuellenLauf

UnverarbeiteteMail (id, absender, betreff, empfangen_am, rohinhalt, fehler)

LlmVerbrauch     (id, jobsuchender_id, zweck, modell, input_tokens, output_tokens, am)
                                              -- zweck: bewerten, vorausfuellen, probe (Testanfrage)

BackupLauf       (id, gestartet, beendet, datei, groesse, fehler, drive_hochgeladen, drive_fehler)
```

Global: Stelle und StellenOrt (ohne Orte aus manuellen Anzeigen, die an der Anzeige hängen und nur für deren Ersteller gelten, § 4.4), Anzeige (außer manuellen), AbfrageAnzeige, Ortscache, Drosselstand, QuellenLauf, UnverarbeiteteMail, BackupLauf, Einstellung.
Pro Jobsuchendem: Kandidatenprofil, Suchprofil, Sichtung, Bewertung, StandVerlauf, LlmVerbrauch, KontoLink, manuelle Anzeigen samt ihren Angaben und Orten. Diese Daten löscht die endgültige Löschung des Kontos (§ 4.1), dazu die Einträge in `QuellenLauf` und `AbfrageAnzeige`, deren Abfrage nur aus Suchprofilen dieses Kontos stammt; Abfragen, die auch andere Konten ergeben, bleiben, ebenso Stellen (vom PO am 11.12.2026 entschieden, § 8; betrifft #139).

Entitäten entstehen jeweils mit dem ersten Ticket, das sie braucht.

## 6. Roadmap

| Meilenstein | Inhalt | Ergebnis |
|---|---|---|
| **M1 – Fundament** | Symfony, Docker Compose, Postgres, `composer check`, CI; Registrierung mit Admin + Schalter offen/zu; Nominatim-Geocoding; Kandidatenprofil inkl. PDF-Upload; Suchprofile | Lauffähiges Grundgerüst |
| **M2 – Erste Quelle** | Messenger + Scheduler, Statusseite, echte BA-Antworten als Testdaten, Normalisieren, Zuordnen, BA-Adapter (Abfragen, Details, Gehalt aus strukturierten Feldern), regulärer Lauf, Voll-Abgleich (mit Aufteilen über 10.000 Treffer), wöchentliches Backup | Stellen laufen automatisch ein |
| **M3 – Sichten & Liste** | Suchprofile ohne eigenen Ort (Umkreis um den Wohnort), harte Kriterien inkl. Keyword-Regeln und Vermittler-Textmuster, Entfernung, Sichten nach dem Zuordnen, neues Sichten, Trefferliste, Detail, Sichtungen-Ansicht, Bewerbungsstand + Verlauf, Testlauf | Im Alltag nutzbar, ohne KI |
| **M3b – Betrieb** | Produktions-Image, `compose.prod.yaml` mit Caddy, Setup-Token, verschlüsseltes Backup nach Google Drive, Heartbeat-Ping, Kopfnavigation auf dem Handy, Server-Wizard, automatisches Deployment; Aufgaben des Betreibers als `po`-Tickets | Läuft dauerhaft auf dem VPS, auch am Handy erreichbar |
| **M3d – Beta** | Kommt vor den restlichen M4-Tickets ([ADR 0007](adr/0007-offene-beta.md)): Mailversand über Gmail SMTP und Registrierung mit Bestätigungsmail, Passwort vergessen und ändern, Konto löschen mit Löschfrist, manuelle Anzeigen privat, Statusseite nur für Admins mit Übersicht zum eigenen Konto in den Einstellungen, Auslastung auf der Statusseite (E1–E7, #135–#140). Außerdem, nicht aus E1–E7, sondern aus „Bekannte Lücken“ in `PROGRESS.md` und Rückmeldungen des PO: Sitzungen in der Datenbank (#141), erste Schritte auf der leeren Trefferliste (#142), Nominatim-Drossel über alle Prozesse (#143). Vor dem Öffnen der Beta außerdem (vom PO am 11.12.2026 entschieden): Lebenslauf und Prioritäten verschlüsselt speichern (#152), Deployment ohne Unterbrechung (#153). Ebenfalls vom PO am 11.12.2026 in M3d: Voll-Abgleich für Anzeigen, deren Abfragen alle nicht mehr laufen (#159, § 4.3). Einrichtung und Öffnen der Registrierung als `po`-Ticket (#144), blockiert durch #135–#143, #152 und #153 | Offen für andere Jobsuchende |
| **M4 – Bewerten** | LLM-Anbindung (Anthropic, Claude Haiku 5.5) mit Tageslimit + Verbrauch, LLM-Bewertung mit Versionierung, automatisches Bewerten und stündliches Nachholen, Score in Trefferliste (Sortierung, Mindest-Score) und Detail, „Neu bewerten“, manuelle Anzeigen per Text, danach per URL (Vorausfüllen); Aufgaben des Betreibers als `po`-Ticket | Sortierung nach Score mit Begründung |
| **M5 – Mehr Quellen** | Arbeitnow, Trennen von Stellen (für sich; global nur durch einen Admin, auf Vorschlag, § 4.4 Punkt 3); danach Auswertung und ggf. Adzuna | Breitere Abdeckung |
| **M6 – Mails** | IMAP-Import der Job-Alerts (echte Mails als Testdaten), unverarbeitete Mails, Tagesmail, Funkstille-Hinweis | Phase 1 komplett |

## 7. Risiken

| Risiko | Gegenmaßnahme |
|---|---|
| BA-API ist inoffiziell, Versionen ändern sich (v4-Suche schon abgeschaltet), Limits undokumentiert | Adapter gekapselt, Drosselung, Testdaten aus echten Antworten, Fehler auf der Statusseite |
| Viele Detail-Abrufe bei der BA | Details nur für neue Anzeigen, Seitenlimit pro Abfrage |
| Voll-Abgleich trifft das Seitenlimit, Stellen werden fälschlich als verschwunden markiert | Nur vollständige Abgleiche markieren; unvollständige werden protokolliert |
| Anzeigen, deren Abfragen alle nicht mehr laufen (§ 4.3), gelten beim Voll-Abgleich als verschwunden, auch wenn die Stelle bei der BA noch offen ist | Regel vom PO am 11.12.2026 so entschieden (§ 8); taucht später wieder eine Anzeige auf, wird die Markierung „nicht mehr ausgeschrieben“ entfernt (§ 4.4 Punkt 4) |
| Filter unscharf, weil kein LLM vorgeschaltet ist (ADR 0002) | Unbekanntes lässt durch; die Bewertung sortiert nach unten |
| Keywords mitten im Wort treffen zu viel („Java“ in „JavaScript“, Ausschluss „Lead“ in „Leader“) | Testlauf zeigt das; Keywords genauer fassen, Sichtungen einsehbar und manuell aufnehmbar |
| Außerhalb des Umkreises fehlen Remote-Stellen ohne Angabe zum Arbeitsmodell (ADR 0003) | Sichtungen einsehbar, „trotzdem aufnehmen“ |
| Vermittler-Textmuster ungenau | Musterliste konfigurierbar; Sichtungen einsehbar, manuell aufnehmbar |
| Firma + Titel verschmilzt verschiedene Positionen | Manuelles Trennen mit Trennregel; global trennt nur ein Admin, ein Jobsuchender trennt für sich und schlägt dem Admin das globale Trennen vor (§ 4.4 Punkt 3, ADR 0007) |
| Nominatim-Limit (1 Anfrage/s) | Cache, Drossel über alle Prozesse (gemeinsamer Stand in der Datenbank), Geocoding asynchron im Worker |
| Mail-Layouts ändern sich | Parser pro Anbieter, Liste „unverarbeitet“ |
| Bewertungen veralten | Datum sichtbar, Hinweis bei geändertem Kandidatenprofil, „alle offenen neu bewerten“ |
| LLM-Kosten laufen aus dem Ruder | Kleines Modell als Standard, eigener API-Key je Jobsuchendem (jeder trägt seine Kosten), eigenes Tageslimit im Jobfinder, Ausgabenlimit in der eigenen Anthropic-Console, eigener Verbrauch in den Einstellungen (§ 4.1, § 4.6), Summen aller auf der Statusseite des Admins (ADR 0007, E4) |
| Lebenslauf und Prioritäten gehen an den LLM-Anbieter | Über das eigene Anthropic-Konto des Jobsuchenden ([ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)). **Offene Frage:** Welcher Rechtstext und ob ein AVV dafür nötig ist, klärt der PO selbst |
| Server-Schlüssel `LLM_KEY_SCHLUESSEL` geht verloren oder passt nach einer Wiederherstellung nicht | Im Passwortmanager des Betreibers sichern (der Wizard zeigt ihn einmal); ein nicht entschlüsselbarer Key gilt als „neu eingeben“ |
| „Stelle per URL“ lässt den Server fremde Adressen abrufen (Anfragen ins interne Netz) | Nur `http`/`https`, keine privaten, lokalen oder Link-local-Adressen, auch nicht nach DNS-Auflösung oder Weiterleitung; höchstens 2 MB und 10 s |
| Offene Registrierung bei öffentlichem Hosting (offene Beta, ADR 0007) | Setup-Token für die erste Registrierung; schließt sich nach dem ersten Nutzer automatisch, bis der Admin sie öffnet; Bestätigungsmail, ohne die kein Konto aktiv wird; Registrierungen, „Mail erneut senden“ und „Passwort vergessen“ gedrosselt; Admin-Schalter |
| Jemand registriert fremde Adressen, die dann Mails vom Jobfinder bekommen | Drosselung pro IP und beim erneuten Senden; ohne Klick auf den Link wird das Konto nie aktiv. Wer eine fremde Adresse vor ihrem Inhaber registriert, übernimmt das Konto nicht ohne Weiteres: Es gilt das Passwort der Registrierung, deren Link geklickt wird, jede neue Registrierung und „Mail erneut senden“ machen ältere Links ungültig, und der Hinweis auf ein unbestätigtes Konto erscheint nur nach richtigem Passwort, dem des neuesten gültigen Links, den auch „Mail erneut senden“ mit demselben Passwort ersetzt (§ 4.1, vom PO am 11.12.2026 entschieden, § 8). Klickt der Inhaber den Link aus der fremden Registrierung, hilft „Passwort vergessen“; dieses Restrisiko ist akzeptiert (§ 4.1, vom PO am 11.12.2026 entschieden, § 8, B3) |
| Last ohne Obergrenzen: viele Konten, Suchprofile und Keywords verlängern die BA-Läufe, Messages stauen sich im einzigen Worker | Auslastung mit Ampel auf der Statusseite; Admin-Schalter schließt die Registrierung; Obergrenzen erst, wenn die Messung sie begründet |
| Gmail begrenzt den Versand (für ein normales Konto rund 500 Empfänger pro Tag) | Mails nur für Bestätigung, Passwort und Löschung; bei vielen Registrierungen auf einmal Registrierung schließen; vor der Tagesmail (M6) neu prüfen |
| Ein fremder Klick in einer offenen Sitzung löscht das Konto | Löschen nur mit Passwort und Rückfrage; 7 Tage Löschfrist mit Link „Löschung abbrechen“ |
| Backups auf demselben Rechner | Zusätzlich verschlüsselt in Google Drive |
| Crypt-Passwort der Drive-Backups geht verloren | Passwort und Salt im Passwortmanager des Betreibers, nicht nur auf dem Server |
| Automatisches Deployment bringt fehlerhaften Code online | Nur nach grüner CI und Prüfung des PRs; Dump vor jedem Deploy; Rollback per Image-Tag |
| Jedes Deployment unterbricht die Seite kurz; laut ADR 0004 kommt ein Deployment ohne Unterbrechung, „wenn es mehrere Nutzer gibt“, und das ist mit der offenen Beta der Fall (ADR 0007) | Deployment ohne Unterbrechung vor dem Öffnen der Beta (#153, vom PO am 11.12.2026 entschieden, § 8); Sitzungen in der Datenbank (#141), damit niemand neu anmelden muss |
| Server ist öffentlich erreichbar | Nur Caddy offen, SSH nur per Key, automatische Sicherheitsupdates, Login-Drosselung |
| Ausfall fällt erst spät auf | Heartbeat-Ping an healthchecks.io mit Mail |
| Datenschutz bei mehreren Nutzern | Konto selbst löschen mit 7 Tagen Löschfrist (Daten in Backups bis zu deren Rotation), manuelle Anzeigen privat, Statusseite nur für Admins, jeder sieht nur seinen eigenen Verbrauch und seine eigenen Abfragen (ADR 0007); LLM-Calls über das eigene Konto jedes Jobsuchenden (ADR 0006); Rechtstext der Datenschutzerklärung klärt der PO (#144). Ab dem zweiten Nutzer: Verschlüsselung sensibler Felder, Löschfunktion. Die Löschfunktion kommt mit E5 (#139); verschlüsselt ist bisher nur der API-Key (ADR 0006); Lebenslauf und Prioritäten werden vor dem Öffnen der Beta ebenso verschlüsselt (#152, vom PO am 11.12.2026 entschieden, § 8). Nie bestätigte Konten werden gelöscht, wenn 7 Tage seit der Registrierung um sind und kein Bestätigungslink mehr gültig ist (§ 4.1). Mit dem Löschantrag werden alle Sitzungen des Kontos ungültig; die endgültige Löschung entfernt auch die Einträge in `QuellenLauf` und `AbfrageAnzeige` zu Abfragen, die nur aus seinen Suchprofilen stammen (§ 4.1, vom PO am 11.12.2026 entschieden, § 8) |

## 8. Noch zu klären

- Die offene Frage zum Datenschutz bei der Bewertung (§ 7): Rechtstext und ob ein AVV nötig ist, klärt der PO selbst (ADR 0006, Q1).

Vom PO am 29.11.2026 entschieden:

- Startwert der Funkstille-Tage: 14 (änderbar in den Einstellungen). Wohnort, Umkreis, Keywords und Mindestgehalt trägt der Jobsuchende selbst ein.
- Hosting auf einem eigenen VPS, externes Backup-Ziel Google Drive (§ 4.9)
- Job-Alerts in einer neuen Gmail-Adresse nur dafür (IMAP), Tagesmail über Gmail SMTP mit App-Passwort
- Zugangsdaten (Gmail-App-Passwort, Drive-Zugang) stehen nur in `.env.local`

Vom PO am 07.12.2026 für den Betrieb entschieden (§ 2, § 4.1, § 4.9, § 4.10, § 6):

- Vor M4 kommt der Meilenstein **M3b – Betrieb**, damit der Jobfinder dauerhaft sammelt und M4 an echten Treffern beurteilt werden kann
- Server: netcup VPS Lite 1 (x86, 4 GB, 6 Monate Laufzeit) mit Debian 13; Hetzner CX23 war nicht bestellbar
- Öffentlich per HTTPS unter einer deSEC-Subdomain, erste Registrierung nur mit Setup-Token. Später vom PO geändert: eigene Domain `jobfinder-mk.de` bei netcup (#71)
- Automatisches Deployment nach Merge ([ADR 0004](adr/0004-automatisches-deployment-nach-merge.md))
- Google-Drive-Backup per rclone, verschlüsselt mit rclone crypt
- Externer Heartbeat-Ping an healthchecks.io
- Aufgaben, die nur der PO erledigen kann, werden eigene Tickets mit Label `po`; die geplante Aufgabe für Tickets überspringt sie. Mehrstufige Einrichtungen bekommen ein Wizard-Skript

Vom PO am 08.12.2026 für den Zugang zum Server bestätigt (§ 4.10, PR #81):

- `deploy` ohne eigenes Passwort, sudo ohne Passwort, Zugang nur per SSH-Key
- Host-Key beim ersten Kontakt per `StrictHostKeyChecking=accept-new` übernehmen

Vom PO am 09.12.2026 für M4 entschieden (#86; § 2, § 3, § 4.3, § 4.4, § 4.6, § 4.7, § 4.10, § 6, § 7):

- **F1 Anbieter und Modell:** Anthropic-API mit Claude Haiku 5.5 (`claude-haiku-5-5`) als Standard, austauschbar über `LLM_MODELL`, angebunden über das offizielle PHP-SDK `anthropic-ai/sdk` (neue Produktions-Abhängigkeit), damals ein globaler Key des Servers nur in `.env.local` (abgelöst durch K1–K8 unten), Antwort als strukturierte Ausgabe mit JSON-Schema. Kosten und Datenschutz in [ADR 0005](adr/0005-bewertung-ueber-die-anthropic-api.md)
- **F2 Tageslimit:** ein globales Limit `LLM_TAGESLIMIT` (Standard 300 Calls pro Kalendertag, alle Zwecke zusammen; seit K3 pro Jobsuchendem), zusätzlich ein Ausgabenlimit in der Anthropic-Console. Am Limit bleiben Treffer „noch nicht bewertet“ und werden am nächsten Tag nachgeholt
- **F3 Nachholen und Bestand:** Neue Treffer werden direkt bewertet; der Scheduler holt einmal pro Stunde Treffer ohne Bewertung nach, solange das Limit reicht, damit auch die vorhandenen Treffer. Nicht bei „Verworfen“ und „Absage“
- **F4 „Alle offenen neu bewerten“:** nur Treffer bei Neu und Interessant; vor dem Start eine Rückfrage mit Anzahl und restlichem Tageslimit
- **F5 Kandidatenprofil geändert:** kein automatisches Neubewerten; Hinweis in der Trefferliste mit dem Button „alle offenen neu bewerten“
- **F6 Sortierung der Trefferliste:** Standard Score absteigend, unbewertete Treffer unten, umschaltbar auf „neueste zuerst“; dazu der Filter Mindest-Score
- **F7 Stelle per URL:** zwei Tickets, erst „per Text“, dann „per URL“ mit abgesichertem Abruf (nur http/https, keine privaten und lokalen Adressen, auch nicht nach Weiterleitung, höchstens 2 MB und 10 s); klappt der Abruf nicht, Einfügen als Text
- **F8 Manuelle Anzeige und Zuordnung:** Anzeige mit Quelle „manuell“, normale Zuordnung über Firma + Titel; gibt es die Stelle schon (z. B. aus der BA), hängt sie dort an und die Sichtung wird manuell aufgenommen. Eine manuelle Anzeige verschwindet nie von selbst

Vom PO am 10.12.2026 entschieden (#87, PR #112; § 4.6, ADR 0005):

- `nyholm/psr7` als zusätzliche Produktions-Abhängigkeit: PSR-7-Implementierung für den HTTP-Client von Symfony (`Psr18Client`), über den das SDK `anthropic-ai/sdk` seine Anfragen schickt

Vom PO am 10.12.2026 entschieden (#117, #118, #119; § 4.1, § 4.6, § 4.10, § 5, § 7, [ADR 0006](adr/0006-eigener-api-key-pro-jobsuchendem.md)):

- **K1–K8:** eigener API-Key pro Jobsuchendem, verschlüsselt mit `sodium_crypto_secretbox` und `LLM_KEY_SCHLUESSEL`; kein globaler API-Key des Servers mehr; Tageslimit pro Jobsuchendem mit `LLM_TAGESLIMIT` als Standard; Prüfung beim Speichern über die kostenlose Modellliste; ein mit 401/403 abgewiesener Key gilt als ungültig; Modell bleibt global; automatisch bewertet werden nur Treffer nach dem Hinterlegen; Anzeige nur „hinterlegt am …“ und die letzten 4 Zeichen
- **Q1–Q7:** Rechtstext klärt der PO selbst; `app:bewerten` und `app:llm:probe` immer mit `--email`; keine Obergrenze für das eigene Tageslimit; zwei Knöpfe „ältere Treffer bewerten“ und „alle offenen neu bewerten“; nach dem Löschen bleiben Bewertungen sichtbar; der Wizard zeigt `LLM_KEY_SCHLUESSEL` einmal; höchstens 5 Key-Prüfungen pro Stunde je Jobsuchendem

Vom PO am 10. und 11.12.2026 für die Dauer der CI entschieden (#131, PR #132; § 4.10):

- Die CI soll auf das realistische Minimum, ohne zusätzliche Actions-Minuten und ohne neue Infrastruktur. Tests auf mehrere Jobs verteilen (Sharding) und ein eigener Runner sind vorerst abgelehnt (10.12.2026)
- Das Ziel „höchstens 75 s, etwa 60 s“ wird nach dem Merge auf `main` gemessen, im Folge-Ticket #146 (11.12.2026)
- Änderungen am Server-Setup, die die CI kürzen, sind erlaubt, und zwar alle drei: schnellerer Healthcheck von `db` in `compose.prod.yaml`, kleineres Produktions-Image und schnellere Schritte im Deploy-Skript; danach neu messen (11.12.2026). Umgesetzt: `db` prüft während des Starts jede Sekunde über TCP, das Deploy-Skript zieht das Image während des Dumps und prüft die Anmeldeseite alle 0,5 s, das Produktions-Image enthält weder die -dev-Pakete der PHP-Erweiterungen noch Git
- Weitere Kürzungen des Deploy-Skripts gehen nur durch Umbau des Produktions-Images: ein Image ohne die Compiler-Schicht des offiziellen PHP-Images und app ohne Supervisor (eigene Container für nginx und php-fpm). Beides kommt in das Folge-Ticket #157, das nach der Messung in #146 entscheidet (11.12.2026)

Vom PO am 11.12.2026 für die offene Beta entschieden (#133; § 2, § 3, § 4.1–§ 4.7, § 4.9, § 4.10, § 5, § 6, § 7, [ADR 0007](adr/0007-offene-beta.md)):

- **E1 Beta-Kreis:** offen für alle, die den Link finden
- **E2 Konto anlegen:** offene Registrierung mit Bestätigungsmail, Konto erst nach dem Klick aktiv, Registrierungen pro IP gedrosselt; Mailversand über Gmail SMTP mit App-Passwort aus M6 vorgezogen; Admin-Schalter bleibt
- **E3 Passwort:** „Passwort vergessen?“ mit Mail-Link (1 Stunde gültig, einmal nutzbar, gedrosselt, immer dieselbe Antwort); „Passwort ändern“ in den Einstellungen mit dem alten Passwort
- **E4 Statusseite:** nur für Admins; jeder Jobsuchende sieht in den Einstellungen eigene LLM-Calls und Tokens, Tageslimit, Zustand des Keys und die Quellenläufe seiner eigenen Abfragen
- **E5 Konto löschen:** mit Passwort; endgültig nach 7 Tagen, bis dahin per Mail-Link rettbar; in der Löschfrist keine Anmeldung, keine BA-Abfragen, keine LLM-Calls; Stellen bleiben; Backups erst mit der Rotation
- **E6 Manuelle Anzeigen privat:** die manuelle Anzeige gehört dem, der sie hinzugefügt hat („hinzugefügt von“); andere sichten eine Stelle nur mit mindestens einer Anzeige einer anderen Quelle und sehen nur diese
- **E7 Obergrenzen:** keine pro Konto, keine Höchstzahl an Konten; die Statusseite zeigt dem Admin die Auslastung
- Meilenstein **M3d – Beta** vor den restlichen M4-Tickets (§ 6)

Genauer gefasst stehen die Entscheidungen in den Tickets #135–#140 von M3d (Wortlaut aus den Abnahmekriterien; so stehen sie in § 3, § 4.1, § 4.3–§ 4.7, dort mit „laut #…“). Der PO hat diese Einzelheiten am 11.12.2026 als Regeln bestätigt (Kommentar in PR #147):

- **#135** (E4): „Der eigene Verbrauch verschwindet von der Statusseite; dort bleibt für den Admin der Verbrauch aller (Summen)“
- **#136** (E7): „Warteschlange: Anzahl wartender Messages je Transport […] und Alter der ältesten wartenden; Messages, die bis zu einem späteren Zeitpunkt warten […], getrennt gezählt und nicht als Stau gewertet“, „BA-Läufe: Laufzeit des letzten regulären Laufs […] im Vergleich zum eingestellten Takt, Laufzeit des letzten Voll-Abgleichs, Zahl der Abfragen eines Laufs“, „Umfang: Zahl der Jobsuchenden (bestätigt, sobald es Bestätigung gibt), aktiver Suchprofile, BA-Abfragen pro Lauf, noch ausgeschriebener Stellen“, „Freier Speicherplatz des Volumes mit den Backups und der Datenbank-Größe“, „Eine Ampel oben auf der Seite: grün, gelb, rot nach festen Schwellen“. Durch die Entscheidung zur Auslastung (unten) angepasst: Statt „noch ausgeschriebener Stellen“ zählt die Statusseite „Stellen mit aktiver Anzeige“
- **#137** (E2): „Mails gehen über den Worker“, „Bestätigungslink (zufälliges Token, nur gehasht gespeichert, 48 Stunden gültig, einmal nutzbar)“, „Anmelden mit unbestätigtem Konto geht nicht, mit Hinweis und „Mail erneut senden“ (gedrosselt)“, „Registriert sich jemand erneut mit einer unbestätigten Adresse, bekommt sie eine neue Mail; eine bestätigte Adresse ergibt dieselbe Antwort wie eine neue, ohne zu verraten, dass es das Konto gibt“, „Bestehende Konten gelten als bestätigt (Migration)“. Ergänzt durch B3, die Entscheidung zum Passwort beim unbestätigten Konto und die zur Löschung nie bestätigter Konten (unten)
- **#138** (E3): „zufälliges Token, nur gehasht gespeichert, 1 Stunde gültig, nur einmal nutzbar; ein neuer Link macht ältere ungültig“, „Anfragen gedrosselt pro Adresse und pro IP“, „bestehende Sitzungen des Kontos werden ungültig“, „Der Konsolenbefehl bleibt“
- **#139** (E5): „„Konto löschen“ mit Passwort und Rückfrage“, „In den 7 Tagen: Anmelden geht nicht (Hinweis auf die Mail), für das Konto entstehen keine BA-Abfragen, kein Sichten und keine LLM-Calls“, „Der Link (nur gehasht gespeichert, bis zum Löschtermin gültig) bricht die Löschung ab“, „Ein täglicher Task im Scheduler löscht fällige Konten endgültig: Kandidatenprofil mit Lebenslauf, Suchprofile, Sichtungen mit Verlauf und Bewertungen, API-Key, LLM-Verbrauch, private manuelle Anzeigen […] und alle Links; Stellen und Anzeigen anderer Quellen bleiben“, „Der letzte Admin kann sein Konto nicht löschen“. Ergänzt (unten): Den Hinweis auf die Mail gibt es nur nach richtigem Passwort; Anzeigen, deren Abfragen alle nicht mehr laufen, gelten beim Voll-Abgleich als verschwunden (Umsetzung #159); mit dem Löschantrag werden alle Sitzungen des Kontos ungültig; die endgültige Löschung entfernt die Einträge in `QuellenLauf` und `AbfrageAnzeige`, deren Abfrage nur aus Suchprofilen des Kontos stammt
- **#140** (E6): „Eine Stelle, die nur manuelle Anzeigen anderer hat, wird für sie nicht gesichtet; bestehende Sichtungen solcher Stellen bei anderen werden beim nächsten Sichten entfernt, außer der Treffer steht ab „Interessant““, „Zuordnen über Fingerprint bleibt: Kommt dieselbe Stelle über die BA, gilt sie für alle, und Trefferliste und Detailansicht zeigen fremde manuelle Anzeigen nicht“, „Der Ersteller sieht seine manuelle Anzeige wie bisher“, „Testlauf eines Suchprofils beachtet die Regel ebenfalls“; Stelle per URL (#93) „übernimmt die Regel“. Durch B4 (unten) angepasst: Bestehende Sichtungen solcher Stellen werden nicht entfernt; es gelten die Regeln für nicht mehr ausgeschriebene Stellen (§ 4.5). Ergänzt (unten): Bestehende manuelle Anzeigen gehören per Migration dem ersten Admin-Konto

Vom PO am 11.12.2026 zu den offenen Fragen aus der Prüfung von PR #147 entschieden (Kommentar in [PR #147](https://github.com/Sproxs/jobfinder/pull/147); § 4.1, § 4.4, § 4.5, § 4.7, § 6, § 7, [ADR 0007](adr/0007-offene-beta.md)):

- **Angaben aus privaten manuellen Anzeigen** (Orte, Beschreibung, Gehalt, Arbeitsmodell, Vermittlerstelle, als erste Anzeige Firma und Titel) gelten nur für den Jobsuchenden, der die Anzeige hinzugefügt hat, nicht für andere (§ 4.4, § 4.5; betrifft #140)
- **E6 zählt nur aktive Anzeigen:** Verschwindet die letzte Anzeige einer anderen Quelle, sichten andere die Stelle nicht mehr; Treffer ab „Interessant“ bleiben (§ 4.5; betrifft #140). Nach B4 (unten) heißt „sichten nicht mehr“: keine neue Sichtung
- **Nie bestätigte Konten** löscht ein täglicher Task 7 Tage nach der Registrierung; die Adresse ist danach wieder frei (§ 4.1; betrifft #137). Präzisiert (unten): erst, wenn außerdem kein Bestätigungslink mehr gültig ist
- **Das erste Konto** einer frischen Instanz (künftiger Admin) gilt ohne Bestätigungsmail als bestätigt, mit Setup-Token, falls gesetzt (§ 4.1; betrifft #137)
- **Verschlüsselung** von Lebenslauf und Prioritäten kommt vor dem Öffnen der Beta (#152 in M3d); die Regel in § 7 bleibt
- **Deployment ohne Unterbrechung** kommt vor dem Öffnen der Beta (#153 in M3d; § 7, ADR 0004)
- **Einzelheiten aus #135–#140** (oben) sind bestätigt
- Die Roadmap (§ 6) nennt #152 und #153; das `po`-Ticket #144 ist auch durch sie blockiert

Vom PO am 11.12.2026 zu den Fragen B1–B3 aus der dritten Prüfung von PR #147 entschieden ([Kommentar in PR #147](https://github.com/Sproxs/jobfinder/pull/147#issuecomment-7632283766); § 3, § 4.1, § 4.4, § 4.5, § 4.7, § 5, Glossar, [ADR 0007](adr/0007-offene-beta.md)):

- **B1 (b) Erst beim nächsten Sichten:** Verschwindet die letzte Anzeige einer anderen Quelle, zählt das nicht als Änderung der Stelle. Die Sichtung anderer fällt erst beim nächsten neuen Sichten weg. Treffer ab „Interessant“ bleiben (betrifft #140). Durch B4 (unten) angepasst: Die Sichtung anderer fällt nicht weg; es gelten die Regeln für nicht mehr ausgeschriebene Stellen
- **B2 (a) Je Jobsuchendem:** Ob eine Stelle ausgeschrieben ist, richtet sich für jeden nur nach den aktiven Anzeigen, die er sehen darf: für andere nach den Anzeigen anderer Quellen, für den Ersteller auch nach seinen manuellen Anzeigen. Das gilt auch für „wieder ausgeschrieben“, das neue Sichten, den Testlauf und die Trefferliste. Der Glossarbegriff wird so gefasst, das Speichermodell legt #140 fest
- **B3 (a) Passwort des geklickten Links:** Es gilt das Passwort aus der Registrierung, deren Link geklickt wird. Jede neue Registrierung und „Mail erneut senden“ machen ältere Links ungültig. Der Hinweis „unbestätigtes Konto“ mit „Mail erneut senden“ erscheint nur nach richtigem Passwort, sonst kommt dieselbe Meldung wie bei falschen Zugangsdaten. Das Restrisiko ist akzeptiert (Abhilfe über „Passwort vergessen“, #138) (betrifft #137)

Vom PO am 11.12.2026 zur Frage B4 aus dem Eintragen von B1–B3 entschieden ([Kommentar in PR #147](https://github.com/Sproxs/jobfinder/pull/147#issuecomment-7635417786); § 3, § 4.5, Glossar, [ADR 0007](adr/0007-offene-beta.md)). Anlass: Nach B1 fiel die Sichtung anderer an einer Stelle, deren aktive Anzeigen für sie alle fremde manuelle Anzeigen sind, beim nächsten neuen Sichten weg, an einer normal abgelaufenen Stelle blieb ein Treffer bei „Neu“ dagegen stehen; daran hätte ein Jobsuchender eine fremde manuelle Anzeige erkennen können.

- **B4 (a) Nicht mehr ausgeschrieben wie jede andere:** Ist eine Stelle für andere nur deshalb noch vorhanden, weil ihre aktiven Anzeigen alle fremde manuelle Anzeigen sind, ist sie für diese anderen eine nicht mehr ausgeschriebene Stelle wie jede andere. Sie bekommt für andere keine neue Sichtung, weder beim Sichten nach dem Zuordnen noch beim neuen Sichten. Bestehende Sichtungen und Treffer bei „Neu“ bleiben stehen. Treffer ab „Interessant“ werden beim neuen Sichten neu berechnet, wie bei jeder nicht mehr ausgeschriebenen Stelle. „Sichten andere die Stelle nicht mehr“ heißt damit „keine neue Sichtung“. Der Wortlaut aus #140 („bestehende Sichtungen … werden beim nächsten Sichten entfernt“) und die Antwort zu B1 („fällt beim nächsten neuen Sichten weg“) werden entsprechend angepasst (betrifft #140)

Vom PO am 11.12.2026 zu den Mängeln aus der Prüfung von PR #147 (Stand f901b85) und zu den bis dahin offenen Fragen für #137 und #139 entschieden ([Kommentar in PR #147](https://github.com/Sproxs/jobfinder/pull/147#issuecomment-7636537007); § 4.1, § 4.3, § 4.4, § 4.7, § 5, § 6, § 7, Glossar, [ADR 0007](adr/0007-offene-beta.md)):

- **Altdaten manueller Anzeigen: dem ersten Admin-Konto zuordnen.** Die Migration setzt `hinzugefuegt_von_id` aller bestehenden manuellen Anzeigen auf das erste Admin-Konto. Sie sind damit für andere privat (E6) und werden mit diesem Konto gelöscht (E5) (§ 4.3, § 5; betrifft #140)
- **Auslastung: eigenes Etikett.** Die Statusseite zählt „Stellen mit aktiver Anzeige“ (serverweit); der Glossarbegriff „nicht mehr ausgeschrieben“ bleibt unverändert und gilt je Jobsuchendem (§ 4.7; betrifft #136)
- **„Eigene Stelle“ nicht mehr in der Avoid-Liste von „Manuelle Anzeige“.** „Eigene Stelle“ bleibt der Begriff fürs Trennen. „Manuell hinzugefügte Stelle“, „manuelle Stellen per Text“, „selbst hinzugefügte Stelle“ u. Ä. heißen in Konzept und ADR 0007 „manuelle Anzeige“ (§ 3, § 4.1, § 4.3, § 4.4 Punkt 3, § 6, § 8 F8, Glossar)
- **Passwort beim unbestätigten Konto: (a) neuester Link.** „Richtig“ heißt: Passwort des neuesten gültigen Bestätigungslinks. „Mail erneut senden“ übernimmt dessen Hash. `Jobsuchender.passwort` wird erst mit dem Klick gesetzt (§ 4.1, § 5, § 7; betrifft #137)
- **Hinweis beim Anmelden in der Löschfrist: nur nach richtigem Passwort.** Mit falschem Passwort kommt dieselbe Meldung wie bei falschen Zugangsdaten, wie bei B3 (§ 4.1; betrifft #139)
- **Voll-Abgleich und ruhende Konten: als verschwunden behandeln** (abweichend von der damaligen Empfehlung, dabei zu bleiben). Anzeigen, deren Abfragen alle nicht mehr laufen, gelten beim Voll-Abgleich als verschwunden. Das gilt auch für Abfragen gelöschter Suchprofile und ändert damit die bisherige Regel in § 4.3, nach der solche Anzeigen nicht verschwanden (§ 4.1, § 4.3, § 7; betrifft #139). Die Umsetzung im Code gehört zu den Tickets #137, #139 und #140; die geänderte Regel für gelöschte Suchprofile muss ein Ticket ausdrücklich übernehmen (`PROGRESS.md`, „Bekannte Lücken“). Das ist seitdem #159 (unten)

Vom PO am 11.12.2026 zu den Mängeln aus der Prüfung von PR #147 (Stand a4a1273) entschieden ([Kommentar in PR #147](https://github.com/Sproxs/jobfinder/pull/147#issuecomment-7638107798); § 4.1, § 4.3, § 4.4, § 4.7, § 5, § 6, § 7, Glossar, [ADR 0007](adr/0007-offene-beta.md)):

- **Suchdaten nach der Löschung: mit dem Konto löschen.** Die endgültige Löschung entfernt Einträge in `QuellenLauf` und `AbfrageAnzeige`, deren Abfrage (`abfrage_schluessel`) nur aus Suchprofilen dieses Kontos stammt. Abfragen, die auch andere Konten ergeben, bleiben (§ 4.1, § 5; betrifft #139)
- **Sitzungen in der Löschfrist: alle ungültig.** Mit dem Löschantrag werden alle Sitzungen des Kontos ungültig, wie beim Passwort-Reset (§ 4.1, § 5; betrifft #139)
- **Erneute Registrierung und Löschung nie bestätigter Konten: erst nach dem letzten Link.** Ein nie bestätigtes Konto wird erst gelöscht, wenn 7 Tage seit der Registrierung um sind **und** kein Bestätigungslink mehr gültig ist (§ 4.1, § 5; betrifft #137)
- **Detailansicht:** zeigt „die Orte und Anzeigen, die der Jobsuchende sehen darf“ statt „alle Orte und Anzeigen“ (§ 4.7)
- **Korrekturen wie in der Mängelliste erwartet:** In ADR 0007 bleiben Mailadressen nie bestätigter Konten „in der Datenbank höchstens 7 Tage, in Backups bis zu deren Rotation“ (mit der Regel zur erneuten Registrierung oben: bis der letzte Bestätigungslink abgelaufen ist); ADR 0002 und `docs/quellen.md` sagen „manuelle Anzeige(n)“ statt „manuell erfasste Stellen“ bzw. „manuelle Stellen“
- **Trennen in der offenen Beta: global trennt nur ein Admin.** Ein Jobsuchender kann eine Stelle für sich trennen (wirkt nur in seinen eigenen Ansichten) und schlägt damit gleichzeitig dem Admin vor, global zu trennen; der Admin trennt global oder lehnt ab. Umsetzung mit dem Trennen in M5 (§ 4.4 Punkt 3, § 4.7, § 6, § 7, Glossar „Stelle“)
- **Ticket für die Voll-Abgleich-Regel:** neues Ticket #159 in M3d übernimmt die Regel, dass Anzeigen, deren Abfragen alle nicht mehr laufen, beim Voll-Abgleich als verschwunden gelten (§ 4.1, § 4.3, § 6)
- **Vorgabe für die weitere Prüfung von #147:** Randfälle, die erst die Umsetzung betreffen, landen als offene Frage im jeweiligen Umsetzungs-Ticket (#137, #139, #140, #159 …) und blockieren #147 nicht mehr. #147 legt die Entscheidungen fest; Einzelheiten der Umsetzung klären die Tickets

Für die Umsetzung offen (nach der Vorgabe oben Sache der Tickets, kein Hindernis für #147):

- **#139:** Wie die Löschung erkennt, welche Abfragen nur aus Suchprofilen des Kontos stammen, auch bei Einträgen aus früheren, inzwischen geänderten oder gelöschten Suchprofilen des Kontos, die heute aus keinem Suchprofil mehr stammen.
- **#139 und #159:** Nach dem Entfernen der `AbfrageAnzeige`-Einträge gehören deren BA-Anzeigen zu keiner Abfrage mehr; der Voll-Abgleich muss sie trotzdem als Anzeigen erkennen, deren Abfragen alle nicht mehr laufen, sonst hielten sie ihre Stellen ausgeschrieben.
- **Trennen (M5):** wie das Trennen für sich gespeichert wird, wo der Admin die Vorschläge sieht und ob ein Admin auch ohne Vorschlag global trennt.
