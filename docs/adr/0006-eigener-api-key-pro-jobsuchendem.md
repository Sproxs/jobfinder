# Eigener API-Key pro Jobsuchendem

Jeder Jobsuchende hinterlegt in den Einstellungen seinen eigenen Anthropic-API-Key; bewertet wird über sein eigenes Konto. Das ersetzt den einen globalen `ANTHROPIC_API_KEY` aus [ADR 0005](0005-bewertung-ueber-die-anthropic-api.md). Anbieter, SDK, Modell und strukturierte Ausgabe aus ADR 0005 bleiben. Vom PO am 10.12.2026 entschieden (#117, #118, #119):

- **K1 Speicherung:** Der Key steht nur verschlüsselt in der Datenbank, mit libsodium (`sodium_crypto_secretbox`, in PHP enthalten, keine neue Abhängigkeit) und einem eigenen Server-Schlüssel `LLM_KEY_SCHLUESSEL` (32 Byte, base64) nur in `.env.local`, erzeugt vom Server-Wizard. Er wird nicht aus `APP_SECRET` abgeleitet. Jedes Speichern nimmt eine neue Nonce. Geht der Server-Schlüssel verloren, geben alle ihren Key neu ein.
- **K2 Kein globaler Key:** `ANTHROPIC_API_KEY` entfällt ganz, auch der Admin hinterlegt seinen Key im eigenen Konto. Ein Key wirkt nur für den Jobsuchenden, der ihn hinterlegt hat. Geändert durch [ADR 0008](0008-ki-freigabe-durch-den-admin.md) (#196): Ein Admin kann einzelnen Jobsuchenden ohne gültigen eigenen Key seinen eigenen Key freigeben (KI-Freigabe); einen globalen Key gibt es weiterhin nicht.
- **K3 Tageslimit:** gilt pro Jobsuchendem und ist in den Einstellungen selbst einstellbar; `LLM_TAGESLIMIT` ist der Standard (300). Ergänzt durch [ADR 0010](0010-bewerbungsunterlagen-im-jobfinder.md) (#210): Das Tageslimit nach K3 gilt für Bewerten und Vorausfüllen; Anschreiben haben ein eigenes Tageslimit (`LLM_TAGESLIMIT_ANSCHREIBEN`, Standard 20).
- **K4 Prüfung beim Speichern:** kostenloser Abruf der Modellliste der Anthropic-API (`GET /v1/models`, kein Token-Verbrauch, zählt nicht ins Tageslimit). Lehnt Anthropic ab oder ist die API nicht erreichbar, wird nichts gespeichert.
- **K5 Ungültig gewordener Key:** Meldet Anthropic 401/403, gilt der Key als ungültig (Zeitpunkt gespeichert); keine Calls mehr für diesen Jobsuchenden, bis er einen neuen hinterlegt, Hinweis in Trefferliste und Einstellungen. Aufgebrauchtes Guthaben pausiert die Calls fürs Bewerten über diesen Key eine Stunde lang (auch über Mitternacht), danach wird es wieder versucht; Anschreiben entwerfen und überarbeiten und das Vorausfüllen fragen trotzdem jedes Mal an, und ein gelungener Call hebt die Pause sofort auf. Die Pause gilt nur für den Key, für den sie entstand. Wegen Guthaben abgelehnte Calls zählen für kein Tageslimit (geändert mit #285, Entscheidungen des PO vom 26.12.2026; vorher pausierte aufgebrauchtes Guthaben wie das Tageslimit bis zum nächsten Tag).
- **K6 Modell:** bleibt global `LLM_MODELL`. Ergänzt durch [ADR 0010](0010-bewerbungsunterlagen-im-jobfinder.md) (#210): Anschreiben nutzen das ebenfalls globale `LLM_MODELL_ANSCHREIBEN`.
- **K7 Bestand:** Automatisch bewertet und nachgeholt werden nur Treffer, die nach dem Hinterlegen des Keys entstanden sind. Ältere Treffer ohne Bewertung bewertet der Jobsuchende auf Knopfdruck.
- **K8 Anzeige:** nie im Klartext, nie im Formular vorbelegt; angezeigt werden nur „hinterlegt am …“ und die letzten 4 Zeichen.
- **Q1 Datenschutz:** Den Rechtstext klärt der PO selbst. Beschrieben wird nur der Ablauf: Lebenslauf, Prioritäten und Stelle gehen über das eigene Anthropic-Konto des Jobsuchenden an Anthropic. Ob und welcher Vertrag (AVV) dafür nötig ist, ist eine offene Frage (Konzept § 7). Entschieden am 14.12.2026 (#208): Mit eigenem Key verarbeitet Anthropic die Daten nach dem Vertrag des Jobsuchenden mit Anthropic; die Datenschutzerklärung nennt das samt Rechtsgrundlage (Vertrag, Art. 6 Abs. 1 lit. b DSGVO).
- **Q2 Konsolenbefehle:** `app:bewerten` und `app:llm:probe` brauchen immer `--email`; es gibt kein Bewerten für alle Jobsuchenden auf einmal.
- **Q3 Keine Obergrenze:** Das eigene Tageslimit ist frei wählbar; die Einstellungsseite weist auf das Ausgabenlimit in der Anthropic-Console hin.
- **Q4 Zwei Knöpfe:** „ältere Treffer bewerten“ (Treffer ohne Bewertung von vor dem Hinterlegen des aktuellen Keys) und „alle offenen neu bewerten“.
- **Q5 Key gelöscht:** Vorhandene Bewertungen bleiben sichtbar, es kommen nur keine neuen hinzu.
- **Q6 Sicherung des Server-Schlüssels:** Der Server-Wizard zeigt `LLM_KEY_SCHLUESSEL` einmal mit dem Hinweis, ihn im Passwortmanager zu sichern (er liegt nicht im Backup). Lässt sich ein gespeicherter Key nicht entschlüsseln (z. B. nach einer Wiederherstellung mit anderem Schlüssel), gilt er als „neu eingeben“ statt als Fehler.
- **Q7 Drosselung:** höchstens 5 Key-Prüfungen pro Stunde je Jobsuchendem (`symfony/rate-limiter`, wie beim Login).

Der Grund: Ab dem zweiten Jobsuchenden würde ein globaler Key die Kosten aller beim Betreiber sammeln und die Daten aller über dessen Konto schicken. Mit dem eigenen Key trägt jeder seine Kosten selbst, setzt sein eigenes Ausgabenlimit in der Anthropic-Console und entscheidet selbst, ob seine Daten an Anthropic gehen.

## Considered Options

- **Globaler Key beim Betreiber (ADR 0005):** einfach, aber Kosten und Datenweitergabe aller Jobsuchenden laufen über ein Konto. Abgelöst.
- **Server-Schlüssel aus `APP_SECRET` ableiten:** ein Secret weniger. Abgelehnt, weil ein Wechsel von `APP_SECRET` (z. B. nach einem Leck der Sessions) sonst alle Keys unbrauchbar machte; die beiden Geheimnisse sollen unabhängig sein.
- **Key im Klartext in der Datenbank:** Abgelehnt; Dumps und Backups enthielten sonst nutzbare Keys.
- **Prüfung mit einem echten Bewertungs-Call:** Abgelehnt, weil er Tokens kostet und ins Tageslimit zählte; die Modellliste prüft den Zugang kostenlos.

## Consequences

- `LLM_KEY_SCHLUESSEL` ist ein weiteres Secret, das nicht im Backup liegt. Ohne ihn lassen sich keine Keys speichern; mit einem anderen Schlüssel sind die gespeicherten unbrauchbar und müssen neu eingegeben werden. Einen Wechsel des Schlüssels (Rotation) gibt es vorerst nicht.
- Seit #152 verschlüsselt derselbe Schlüssel mit demselben Verfahren auch Lebenslauf und Prioritäten jedes Kandidatenprofils (gespeichert mit dem Präfix `verschluesselt:v1:`). Für sie gibt es kein „neu eingeben“: Lassen sie sich nicht entschlüsseln, zeigt die Seite einen Hinweis und überschreibt nichts; ohne den Schlüssel lässt sich kein Kandidatenprofil speichern.
- Weil die Keys der Jobsuchenden nicht in der Umgebung stehen, maskiert das Log jedes Muster `sk-ant-…` statt nur eines bekannten Keys.
- Ohne eigenen Key wird für diesen Jobsuchenden nicht bewertet; Bewertungen von vorher bleiben sichtbar.
- Ältere Treffer werden nicht automatisch nachbewertet, damit das Hinterlegen eines Keys nicht unbemerkt viele Calls auf einmal auslöst.
