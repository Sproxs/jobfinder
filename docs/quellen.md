# Jobfinder – Quellen: Fakten & Folgen fürs Konzept

Stand: 23.11.2026. Grundlage sind die öffentliche Doku und Specs, nicht live abgerufene Antworten (siehe „Noch nicht verifiziert“). Wie das Tool die Quellen nutzt, steht in `docs/konzept-phase-1.md` § 4.3.

## Bundesagentur für Arbeit (Jobsuche-API, inoffiziell dokumentiert)

**Zugang:** Header `X-API-Key: jobboerse-jobsuche`, kein Account nötig. Rate-Limits und Höchstwerte für `size`/`page` sind nicht dokumentiert. Die Doku nennt sowohl `/pc/v4/jobs` als auch `/pc/v6/jobs`, ohne den Unterschied zu erklären. Doku: https://github.com/bundesAPI/jobsuche-api

**Ablauf:** zwei Stufen
1. Suche `/pc/v6/jobs` (bzw. `v4`)
2. Details pro Anzeige `/pc/v4/jobdetails/{base64(refnr)}`

**Suchparameter:** `was`, `wo`, `umkreis`, `berufsfeld`, `arbeitgeber`, `angebotsart` (1 = Arbeit), `befristung`, `arbeitszeit` (`vz`, `tz`, `ho` = Heim-/Telearbeit …), `zeitarbeit` (true/false), `pav` (private Arbeitsvermittlung, true/false), `veroeffentlichtseit` (0–100 Tage), `page`, `size`

**Suchergebnis pro Anzeige:** `refnr`, `hashId`, `beruf` (**kein Titel!**), `arbeitgeber`, `arbeitsort` (plz, ort, region, land, `koordinaten.lat/lon`), `aktuelleVeroeffentlichungsdatum`, `eintrittsdatum`, `modifikationsTimestamp`, `externeUrl`

**Details pro Anzeige (u. a.):** `stellenangebotsTitel`/`titel`, `stellenbeschreibung`, `verguetung` (**Freitext**), `arbeitszeitmodelle`, `branche`, `branchengruppe`, `arbeitsorte[]` (mehrere Orte mit Koordinaten), `befristung`, `betriebsgroesse`, `ersteVeroeffentlichungsdatum`, `anzeigeAnonym`, `allianzpartner`/`allianzpartnerUrl`

**Folgen**
- **Pro neuer Anzeige ist ein Detail-Call nötig.** Titel, Beschreibung, Branche und Gehalt gibt es nur in den Details. Die Keyword-Prüfung auf den Titel braucht sie also.
- **Es gibt kein Vermittler-Flag in der Antwort.** Zeitarbeit und private Vermittlung lassen sich nur *über die Abfrage* ausschließen (`zeitarbeit=false`, `pav=false`).
- **Es gibt kein Remote-Feld.** Homeoffice lässt sich nur über die Abfrage `arbeitszeit=ho` filtern. Zwischen „remote“ und „hybrid“ unterscheidet die BA nicht.
- **Das Gehalt (`verguetung`) ist Freitext, kein Min/Max.** Nur eindeutige Angaben werden per Regex gelesen, alles andere gilt als unbekannt.
- **Inkrementelle Abfragen sehen alte Anzeigen nie wieder.** Ob eine Anzeige verschwunden ist, zeigt nur der wöchentliche Voll-Abgleich ohne Datumsgrenze.
- Die Branche ist vorhanden, der Branchenfilter funktioniert also für die BA.
- Mehrere Orte pro Anzeige liefert die BA direkt (`arbeitsorte[]`), samt Koordinaten.
- `allianzpartner` zeigt, dass die Anzeige von einer Partnerbörse kommt. Das ist ein Hinweis auf mögliche Duplikate.

## Adzuna (offizielle API)

**Zugang:** `app_id` + `app_key` als Query-Parameter, kostenlose Registrierung. Deutschland ist mit dem Ländercode `de` abgedeckt. Kontingent im Free-Tier laut einer Drittquelle ca. **1.000 Calls/Monat** (beim Registrieren prüfen). Doku: https://developer.adzuna.com/docs/search

**Suchparameter:** `what`, `what_exclude`, `where`, `salary_min`, `full_time`, `permanent`, `results_per_page`, `sort_by` (weitere laut interaktiver Doku, z. B. Umkreis und Alter)

**Ergebnisfelder:** `id`, `title`, `description` (**nur Ausschnitt**), `company.display_name`, `location.display_name`, `location.area[]`, `latitude`, `longitude`, `salary_min`, `salary_max`, **`salary_is_predicted`**, `contract_type`, `contract_time`, `category`, `created`, `redirect_url`

**Folgen**
- **Adzuna schätzt Gehälter.** Ist `salary_is_predicted = 1`, ist das laut Glossar *kein* Gehalt und wird verworfen.
- Die Beschreibung ist nur ein Ausschnitt, deshalb bekommt die Bewertung `konfidenz: niedrig` (wie bei Alert-Mails).
- Kein Remote-Feld und kein Vermittler-Flag, also nur Textmuster.
- Bei ca. 1.000 Calls/Monat bleiben grob 30 Calls pro Tag. Das reicht nur für wenige Abfragen und Seiten, daher ein festes Tagesbudget im Adapter.
- Adzuna aggregiert andere Börsen, es wird also viele Überschneidungen mit der BA geben.

## Arbeitnow (offene API)

**Zugang:** `GET https://www.arbeitnow.com/api/job-board-api`, kein Key, **keine dokumentierten Filterparameter**. Es ist ein kompletter Feed mit Seiten.

**Felder pro Anzeige:** `slug`, `company_name`, `title`, `description` (HTML), `remote` (bool), `url`, `tags[]`, `job_types[]`, `location` (Freitext), `created_at` (Unix-Zeit)

**Folgen**
- Suchprofile lassen sich nicht in eine Abfrage übersetzen. Wir holen die neuesten Seiten und filtern lokal. Sobald nur noch bekannte `slug`s kommen, wird abgebrochen.
- **Keine Koordinaten**, nur Ortsnamen, also brauchen wir Geocoding.
- Kein Gehaltsfeld, Gehalt steht höchstens im Text.
- `remote` ist ein echtes Feld, die einzige Quelle mit expliziter Remote-Angabe.
- Antworten sind groß (Seiten mit mehreren MB), daher nur wenige Seiten pro Lauf.

## Geocoding: Nominatim (OpenStreetMap)

Arbeitnow, Alert-Mails, manuelle Stellen, Suchorte und der Wohnort liefern nur Ortsnamen oder PLZ. Entschieden: Nominatim.
- Höchstens 1 Anfrage pro Sekunde, Ergebnisse dauerhaft cachen (`Ortscache`)
- Laut Nutzungsrichtlinie ist ein identifizierender User-Agent Pflicht (App-Name + Kontakt). Vor der Umsetzung die aktuelle Richtlinie prüfen: https://operations.osmfoundation.org/policies/nominatim/
- Kein Treffer → Ort ohne Koordinaten, die Entfernung ist dann unbekannt und schließt nicht aus

Umsetzung (#3):
- Anfrage: `GET https://nominatim.openstreetmap.org/search?q=<ort>&format=jsonv2&countrycodes=de&limit=1`, `Accept-Language: de`, Timeout 10 s. Ausgewertet werden nur `lat` und `lon` des ersten Treffers.
- User-Agent aus `NOMINATIM_USER_AGENT`. `.env` setzt App-Name und Repo-URL; die eigene Kontaktadresse gehört in `.env.local`.
- Cache-Schlüssel ist die Anfrage getrimmt, mit zusammengefasstem Leerraum und kleingeschrieben („ PENZBERG “ = „penzberg“).
- „Kein Treffer“ (leere Liste) wird dauerhaft gecacht. Technische Fehler (Netz, HTTP-Fehlerstatus wie 429/5xx, kaputte oder unerwartete Antwort) ergeben ebenfalls „unbekannt“, werden aber nicht gecacht, damit der nächste Aufruf es erneut versucht.
- Die Drossel gilt pro Prozess.
- Zum Ausprobieren: `bin/console app:geocode "<ort>"`
- Live geprüft am 23.11.2026: Fixtures unter `tests/Fixtures/nominatim/` sind echte Antworten (Penzberg, 82377, kein Treffer). `lat`/`lon` kommen als Strings, „kein Treffer“ ist eine leere Liste mit HTTP 200.

## Noch nicht verifiziert

Die Antworten sind noch nicht live geprüft. Zu Beginn von M2 werden echte Antworten der BA gespeichert (Ticket „BA-Testdaten sichern“), die der anderen Quellen in ihrem jeweiligen Meilenstein, ebenso echte Alert-Mails (StepStone, LinkedIn, Indeed). Besonders zu prüfen:
- v4 vs. v6 bei der BA, tatsächliche Feldnamen, Höchstwert für `size`
- wie `verguetung` in der Praxis aussieht (wie oft befüllt, welche Formate)
- ob `zeitarbeit=false`/`pav=false` zuverlässig filtert
- ob eine Abfrage ohne `veroeffentlichtseit` alle aktiven Anzeigen liefert (für den Voll-Abgleich)
- Kontingent und Parameter bei Adzuna für `de`
- Seitenaufbau und Sortierung bei Arbeitnow
