# Bewerbungsunterlagen im Jobfinder

Phase 1 schloss das Bewerben aus: Der Jobfinder sollte Stellen finden, prüfen und bewerten, Anschreiben und Bewerbungsmappe standen ausdrücklich unter „Nicht in Phase 1“ (Konzept § 1). Ab „Beworben“ endete die Hilfe beim Bewerbungsstand und den Notizen; Unterlagen, Termine und Ansprechpartner lagen außerhalb. Der PO will die Bewerbung selbst im Jobfinder vorbereiten und verwalten. Vom PO am 15.12.2026 per Grilling entschieden und mit dem Entwurf von #210 freigegeben:

- **B1 Umfang:** Der Jobfinder verwaltet Bewerbungen und bereitet die Unterlagen vor. **Abschicken bleibt beim Menschen:** kein Versand an Firmen, kein Ausfüllen fremder Formulare.
- **B2 Kein Objekt „Bewerbung“:** Alles hängt am Treffer (technisch an der `Sichtung`), wie Bewerbungsstand und Notizen. „Bewerbung“ bleibt ein Wort der Oberfläche; neue Begriffe im Glossar sind Dokument, Bewerbungsmappe, Anschreiben, Termin, Ansprechpartner und Laufende Bewerbung. Funkstille bleibt ein Hinweis, kein Stand.
- **B3 Dateien in der Datenbank:** Dokumente (PDF, JPG, PNG; höchstens 10 MB je Datei und 50 MB je Konto) stehen samt Name und Dateiname verschlüsselt in der Datenbank, ebenso die Namen der Dokumente in jeder festgehaltenen Mappe, mit Verfahren und Schlüssel des Lebenslaufs (`LLM_KEY_SCHLUESSEL`, ADR 0006), nicht in einem Volume. So sind sie ohne Weiteres in Backup, Wiederherstellung und Kontolöschung enthalten. Ansprechpartner (Daten Dritter) und Anschreiben sind ebenso verschlüsselt.
- **B4 Anschreiben mit KI:** Entwurf je Treffer aus Kandidatenprofil, Stelle, den Ansprechpartnern des Treffers (falls vorhanden) und optionalem Musteranschreiben, frei bearbeitbar, „neu entwerfen“ mit Rückfrage und „überarbeiten per Anweisung“, je ein LLM-Call. Kein PDF-Layout: Der Text wird kopiert, das fertige Anschreiben als PDF-Dokument hochgeladen. Ergänzung vom 15.12.2026 (Entscheidung des PO zu #215, Option C): Die Ansprechpartner gehen mit allen Angaben (Name, Rolle, E-Mail, Telefon) in den Prompt und damit als Daten Dritter an Anthropic, aber nur beim Entwurf eines Anschreibens zu ihrem Treffer; die Datenschutzerklärung nennt das.
- **B5 Eigenes Modell und Tageslimit:** Anschreiben nutzen `LLM_MODELL_ANSCHREIBEN` (Standard Claude Sonnet 5.5) statt `LLM_MODELL` (Haiku) und haben ein eigenes Tageslimit (Standard 20, `LLM_TAGESLIMIT_ANSCHREIBEN`, je Jobsuchendem einstellbar), mit eigenem Verbrauch (Zwecke `anschreiben` und `ueberarbeiten`). Das bisherige Tageslimit gilt weiter für Bewerten und Vorausfüllen. Das ergänzt ADR 0006 K3 und K6.
- **B6 Nur mit eigenem API-Key:** Anschreiben laufen nicht über die KI-Freigabe (ADR 0008); wer nur die Freigabe hat, sieht einen Hinweis. Das grenzt ADR 0008 F6 ab.
- **B7 Mappe:** Je Treffer ausgewählte Dokumente (zur Auswahl die allgemeinen und die dieses Treffers; vorausgewählt alle dieses Treffers und die als Standard markierten allgemeinen) in der Reihenfolge Anschreiben, Lebenslauf, Zeugnisse, Sonstiges, als eine PDF und als ZIP; jeder Download wird festgehalten. Neue Abhängigkeiten dafür: Debian-Paket `qpdf` im Image und ein kleines Composer-Paket, das Bilder als PDF-Seite schreibt: `setasign/fpdf`. Ergänzung vom 15.12.2026 (Entscheidung des PO zu #217, Frage 1, Option B, [PR #228](https://github.com/Sproxs/jobfinder/pull/228)): `setasign/fpdf` verlangt ab 1.8.3 die PHP-Erweiterung `gd`; sie kommt ins Dev- und ins Produktions-Image. GD schreibt jedes PNG vor FPDF neu (ohne Zeilensprung, 8 Bit, Transparenz als Alphakanal), weil FPDF Zeilensprung, 16 Bit und Alphawerte einer Palette nicht kennt; ein eigener PDF-Schreiber entfällt.
- **B8 Verwaltung:** Termine (mit .ics, ohne Kalenderdienst), Ansprechpartner, Übersicht der laufenden Bewerbungen, Funkstille-Hinweis in der App mit „Nachfassen“; per Mail erst mit der Tagesmail (M6).
- **B9 Roadmap:** eigener Meilenstein „M7 – Bewerben“ nach der Beta, vor M5 und M6.

Einzelheiten stehen im Konzept, § 4.11.

Der Grund: Der Jobsuchende soll nicht für jede Bewerbung zwischen Jobfinder, Dateiablage, Kalender und Textverarbeitung wechseln. Was er für eine Bewerbung braucht (Anzeige, Bewertung, Unterlagen, Termine, Kontakte), liegt dann an einer Stelle. Das Abschicken bleibt beim Menschen, weil jede Firma andere Wege hat (Portal, Formular, Mail) und eine automatisch verschickte Bewerbung im Namen des Jobsuchenden nicht zurückzuholen ist.

## Considered Options

- **Weiter ohne Bewerben (Phase 1 wie bisher):** am einfachsten, aber die Unterlagen liegen weiter verstreut. Vom PO verworfen.
- **Bewerbungen auch abschicken (Mail, Formulare):** spart den letzten Schritt. Vom PO verworfen: fremde Formulare ändern sich, und eine verschickte Bewerbung lässt sich nicht zurückholen.
- **Dateien in einem Volume statt in der Datenbank:** kleinere Dumps. Verworfen, weil Backup, Wiederherstellung und Kontolöschung die Dateien dann eigens mitnehmen müssten.
- **Eigenes Objekt „Bewerbung“:** Verworfen; der Treffer trägt schon Bewerbungsstand, Verlauf und Notizen, ein zweites Objekt verdoppelte das.
- **Anschreiben mit dem Bewertungsmodell und im selben Tageslimit:** einfacher. Verworfen: Haiku schreibt schwächer, und Anschreiben-Calls würden das Bewerten verdrängen.
- **Anschreiben auch über die KI-Freigabe:** Verworfen; die teureren Calls sollen nicht auf Kosten eines Admins laufen.
- **PDF-Layout für das Anschreiben im Jobfinder:** Verworfen; die eigene Word-Vorlage des Jobsuchenden bleibt der Ort für das Layout.
- **Anbindung an Google Kalender:** Verworfen; eine Kalenderdatei reicht und braucht keinen weiteren Zugang.

## Consequences

- Neue Tabellen `dokument`, `termin`, `ansprechpartner`, `anschreiben` und `mappe`, das Musteranschreiben im Kandidatenprofil und `tageslimit_anschreiben` am Jobsuchenden (Konzept § 5).
- Die Backups werden größer, bis zu 50 MB je Konto; der freie Platz des Backup-Volumes steht auf der Statusseite (Konzept § 7).
- Mehr Daten hängen an `LLM_KEY_SCHLUESSEL`: Geht er verloren, sind auch Dokumente, Ansprechpartner und Anschreiben unbrauchbar.
- Dateien und Daten Dritter (Zeugnisse, Ansprechpartner) liegen im Jobfinder; die Datenschutzerklärung bekommt einen Absatz dazu, bevor M7 online geht. Den Rechtstext prüft der PO.
- Neue Produktions-Abhängigkeiten `qpdf` (Image), `setasign/fpdf` (Composer) und die PHP-Erweiterung `gd` (Image) für Bilder als PDF-Seite.
- Ein Anschreiben kostet mit Sonnet ein Vielfaches einer Bewertung; jeder Call ist ein Knopfdruck des Jobsuchenden über sein eigenes Konto, begrenzt durch das eigene Tageslimit.
