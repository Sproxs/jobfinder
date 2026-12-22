# Jobfinder – Quellen: Fakten & Folgen fürs Konzept

Stand: 25.11.2026. Die BA ist live geprüft (#7, siehe unten), die übrigen Quellen beruhen noch auf der öffentlichen Doku und Specs (siehe „Noch nicht verifiziert“). Wie das Tool die Quellen nutzt, steht in `docs/konzept-phase-1.md` § 4.3.

## Für jeden automatischen Quellen-Adapter: Rohdaten und `AnzeigeNeuLesen`

Seit #233 (Trennen durch einen Admin, Konzept § 4.4 Punkt 3) gilt für jede automatische Quelle:
- **Rohdaten speichern:** Jede Anzeige speichert in `rohdaten` (JSON) die Antwort der Quelle, aus der sie normalisiert wurde. Die Zuordnung ersetzt die Rohdaten einer bekannten Anzeige auf oberster Ebene (`array_replace`); was nur beim ersten Abruf kommt, gehört deshalb unter einen eigenen Schlüssel, damit es erhalten bleibt.
- **Leser mitbringen:** Jeder Adapter bringt eine Umsetzung von `App\Service\Zuordnung\AnzeigeNeuLesen` mit (Tag `app.anzeige_neu_lesen`, kommt über das Interface automatisch). Sie liest eine gespeicherte Anzeige aus ihren `rohdaten` genau so ins gemeinsame Schema (`NormalisierteAnzeige`) wie die Normalisierung beim Einsammeln, am besten, indem sie dieselbe Normalisierung aufruft.
- **Die Rohdaten müssen dafür reichen:** Alles, was die Normalisierung für Orte und die unbekannten Angaben (Beschreibung, Branche, Arbeitsmodell, Gehalt, Vermittlerstelle) braucht, muss in `rohdaten` stehen. Reichen sie nicht oder fehlt der Leser, gibt es für die Quelle kein Neu-Lesen, und das Trennen lehnt an Stellen mit Anzeigen dieser Quelle mit einer Meldung ab (eine manuelle Anzeige lässt sich dort trotzdem abtrennen).
- Manuelle Anzeigen brauchen keinen Leser, ihre Angaben stehen an der Anzeige.

## Bundesagentur für Arbeit (Jobsuche-API, inoffiziell dokumentiert)

Live geprüft am 24.11.2026 mit `bin/console app:ba:probe`. Die Antworten liegen anonymisiert unter `tests/Fixtures/ba/`; `abrufe.json` listet jede Datei mit Pfad, HTTP-Status und Content-Type. Doku der Community: https://github.com/bundesAPI/jobsuche-api. Sie beschreibt noch die alte v4-Suche, vieles davon stimmt nicht mehr.

**Zugang:** `https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/…` mit Header `X-API-Key: jobboerse-jobsuche`, kein Account nötig. Ohne Key kommt 403. Der User-Agent spielt keine Rolle.

**Versionen: v6 für die Suche, v4 für Details.** Eine andere Wahl gibt es nicht:
- Suche `/pc/v6/jobs`: funktioniert.
- Suche `/pc/v4/jobs`: **abgeschaltet**, 403 mit `text/plain` und leerem Inhalt („No match found for request“ in der Statuszeile). `v3`, `v5` und `/pc/v4/app/jobs` ergeben ebenfalls 403.
- Details `/pc/v4/jobdetails/{base64(refnr)}`: funktioniert (Base64 mit Padding, z. B. `…LVM=`). `v6/jobdetails` und andere Versionen ergeben 403, die Referenznummer ohne Base64 ergibt 404.

**Suchparameter (v6):** `was`, `wo`, `umkreis`, `angebotsart` (1 = Arbeit), `arbeitszeit`, `zeitarbeit` (true/false), `pav` (true/false), `veroeffentlichtseit` (Tage), `page` (ab 1), `size`. Laut Facetten außerdem: `befristung` (1 = befristet, 2 = unbefristet, 3 = keine Angabe) und `berufsfeld` (Name als Wert), beide live geprüft (siehe „Facetten zum Aufteilen“); `arbeitgeber`, `branche` (Zahlencodes) nicht geprüft.

**Suchantwort:** `maxErgebnisse`, `page`, `size`, `woOutput` (bereinigter Ort, Suchmodus, Koordinaten; nur mit `wo`), `facetten` (Zählungen u. a. für `verguetung`, `zeitarbeit`, `pav`, `homeoffice`, `arbeitszeit`, `branche`, `veroeffentlichtseit`, `arbeitgeber`, `beruf`) und `ergebnisliste`. Ohne Treffer **fehlt `ergebnisliste` ganz**, es gibt keine leere Liste.

**Suchergebnis pro Anzeige (v6):**
- `referenznummer` (statt `refnr`), `stellenangebotsTitel` (**der Titel ist da**), `firma` (statt `arbeitgeber`), `arbeitgeberKundennummerHash`, `chiffrenummer`
- `stellenlokationen[]`: `adresse` (`strasse`, `hausnummer`, `plz`, `ort`, `region`, `land`), `breite`, `laenge`; mehrere Orte pro Anzeige möglich. Mit `wo` zusätzlich `entfernung` (km).
- Vergütung strukturiert: `verguetungsangabe`, `artDerVerguetung`, `gehaltsspanneVon`, `gehaltsspanneBis`, `festgehalt` (siehe unten)
- Homeoffice: `homeofficemoeglich` (bool), `homeofficetyp` (`NACH_VEREINBARUNG`, `ANGABE_IN_PROZENT`), `homeofficeprozent`. In den meisten Anzeigen fehlen alle drei (PHP/München: 68 von 83).
- Arbeitszeit: `arbeitszeitVollzeit`, `arbeitszeitTeilzeitVormittag/Nachmittag/Abend/Flexibel`, `arbeitszeitSchichtNachtWochenende`; dazu `vertragsdauer` (`UNBEFRISTET`, `BEFRISTET`, `KEINE_ANGABE`), `befristungInMonaten`, `eintrittszeitraum.von`
- Daten: `datumErsteVeroeffentlichung`, `veroeffentlichungszeitraum.von`, `aenderungsdatum`
- `hauptberuf`, `alternativBeruf1/2`, `alleBerufe[]`, `weitereBerufe[]`, `externeURL`, `quereinstiegGeeignet`, `istGeringfuegigeBeschaeftigung`, `stellenangebotsart` (`ARBEIT`)
- **Nicht** enthalten: Beschreibung, Branche, Vermittler-Flags

**Details pro Anzeige (v4):** alle Felder der Suche (ohne `entfernung`), dazu `stellenangebotsBeschreibung` (Freitext mit Markdown: Überschriften `#`–`####`, `**fett**`, Aufzählungen mit `-`, Links; gespeichert wie geliefert, die Detailansicht stellt es formatiert dar, #100), `istArbeitnehmerUeberlassung`, `istPrivateArbeitsvermittlung`, `istBetreut`, `istBehinderungGefordert`, `allianzpartnerName`, `allianzpartnerUrl`. **Keine Branche**, in keiner der rund 30 geprüften Anzeigen. Die Vermittler-Flags fehlen bei manchen Anzeigen ganz. Kontaktdaten (Namen, Mail, Telefon) stehen nur im Freitext der Beschreibung.

**Vergütung** (`tests/Fixtures/ba/verguetung.json`: 92 verschiedene Angaben aus 5 Suchen mit je 100 Anzeigen):
- `verguetungsangabe`: `KEINE_ANGABEN` (342 der 500 Anzeigen), `JAHRESGEHALT`, `STUNDENLOHN`. `MONATSGEHALT` kam nicht vor, die Facette `verguetung` kennt auch nur `jahr` und `stunde`.
- `artDerVerguetung`: `GEHALTSSPANNE` (dann `gehaltsspanneVon`/`gehaltsspanneBis`) oder `FESTGEHALT` (dann `festgehalt`)
- Beträge in Euro für den genannten Zeitraum, mal ganze Zahl (`50000`), mal Kommazahl (`50000.0`, `15.67`)
- Ein Freitextfeld `verguetung` gibt es nicht mehr. Gehaltsangaben als Text stehen höchstens in der Beschreibung.

**Beobachtetes Verhalten**
- **`size`:** höchstens 500, ab 501 kommt 400.
- **Blättern:** `page × size` höchstens 10.000 (z. B. `size=100&page=101` → 400). Mehr als 10.000 Anzeigen pro Abfrage sind nicht erreichbar. `page=0` → 400. Eine Seite hinter dem letzten Treffer, aber unter dem Limit → 200 ohne `ergebnisliste`.
- **`zeitarbeit=false`/`pav=false` filtern zuverlässig.** PHP/München/25 km: 83 Anzeigen, mit `zeitarbeit=false` 48, mit `pav=false` 66, mit beiden 31; die Facetten zählen entsprechend. In den Details dieser 31 sind `istArbeitnehmerUeberlassung` und `istPrivateArbeitsvermittlung` immer `false` oder fehlen.
- **`arbeitszeit=ho` liefert immer 0 Treffer**, auch wenn Anzeigen `homeofficemoeglich: true` haben. Die Facette `arbeitszeit` kennt nur noch `vz`, `tz`, `snw`. Einen Parameter `homeoffice` gibt es (unbekannte Parameter werden sonst ignoriert), er lehnt aber alle geprüften Werte mit 400 ab (`true`, `1`, `nv_true`, `prozentual`, `NACH_VEREINBARUNG` …).
- **Facetten zum Aufteilen:** Bei `was=Entwickler` deutschlandweit (3.292 Treffer) ergeben die Zählungen von `befristung` (3 Werte) und `berufsfeld` (52 Werte) zusammen genau `maxErgebnisse`; jede Anzeige hat dort also genau einen Wert. Andere Facetten (`branche`, `arbeitszeit`, `arbeitsort`) decken nicht alle Treffer ab oder zählen doppelt.
  **Live geprüft am 27.11.2026** mit `bin/console app:ba:probe-aufteilung` (`was=Mitarbeiter` deutschlandweit, 39.720 Treffer, 143 Anfragen; Antworten und Bericht `aufteilung.json` unter `tests/Fixtures/ba/aufteilung/`, geprüft in `BaFixturesTest` und `BaAufteilungTest::testZerlegtDieEchteAbfrageVollstaendig`):
  - **`befristung` teilt genau:** `befristung=1` (befristet) 2.927, `=2` (unbefristet) 24.519, `=3` (keine Angabe) 12.274, zusammen genau 39.720.
  - **`berufsfeld` teilt genau** (137 Werte), auch Werte mit Komma wie „Lagerwirtschaft, Post und Zustellung, Güterumschlag“ (32 solche Werte, als Parameter URL-kodiert). Jede Teilabfrage hat genau so viele Treffer, wie die Facette im selben Moment für den Wert zählt. Die Summe der Teilabfragen kam auf 39.719 statt 39.720, weil sich der Bestand während der Probe geändert hat: Bei „Verkauf Bekleidung, Elektro, KFZ, Hartwaren“ zählte die erste Antwort 380, eine Minute später zählte die Facette in der Antwort der Teilabfrage selbst 379, ebenso viele wie ihre Treffer.
  - **Die kombinierte Teilabfrage stimmt:** `befristung=2&berufsfeld=Lagerwirtschaft, Post und Zustellung, Güterumschlag` hat 2.355 Treffer, genau die Zählung von `berufsfeld` in der Teilabfrage `befristung=2`.
  - **Die Facette des eigenen Filters zählt ohne diesen Filter:** In der Antwort auf `befristung=2` zählt `befristung` weiter alle drei Werte (2.927/24.519/12.274), die übrigen Facetten zählen nur innerhalb der Teilabfrage. Nach einer schon benutzten Facette lässt sich also nicht erneut zerlegen; `BaAufteilung` nimmt sie deshalb aus der Liste.
  - **Folge für den Voll-Abgleich:** Ändert sich der Bestand zwischen der ersten Seite und den Teilabfragen so, dass Anzeigen wegfallen, erreichen die Teilabfragen `maxErgebnisse` nicht, und die Abfrage bleibt unvollständig (sicher, es verschwindet nichts). In der Probe traf das 1 von 140 Teilabfragen.
- **Ohne `veroeffentlichtseit` kommen alle aktiven Anzeigen:** gleiche Anzahl wie mit `veroeffentlichtseit=100` und wie die Facette `veroeffentlichtseit.alle` (83). Für den Voll-Abgleich taugt die Abfrage, solange sie unter 10.000 Treffern bleibt.
- **Fehler:** ungültige Parameter → 400 mit `{"timestamp", "logref", "messages": [{"code": "EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT", "path": "<parameter>", "detail": "Wert ungültig"}]}`. Unbekannte Anzeige in den Details → 404 mit `{"timestamp", "messages": [{"code": "STELLENANGEBOT_NICHT_GEFUNDEN"}]}`, vereinzelt auch mit leerem Inhalt.
- **Rate-Limits:** keine beobachtet. Rund 150 Anfragen mit etwa 1–2 pro Sekunde liefen ohne 429. Jede Antwort trägt den Header `X-API-BLOCKED: 0`. Der BA-Client hält zwischen zwei Anfragen `BA_ABSTAND_SEKUNDEN` Abstand (Standard 1 Sekunde, pro Prozess).
- **Blättern im Jobfinder:** `BA_SEITENGROESSE` Anzeigen pro Seite (Standard 100) und höchstens `BA_SEITENLIMIT` Seiten pro Abfrage (Standard 10, also 1.000 Anzeigen); der Aufrufer kann ein eigenes Limit setzen. Der Voll-Abgleich nimmt `BA_VOLL_ABGLEICH_SEITENLIMIT` (Standard 100, also bis zur 10.000er-Grenze). Seiten mit `page × size` über 10.000 werden gar nicht erst abgefragt.

**Folgen** (vom Nutzer am 25.11.2026 entschieden, im Konzept § 4.3 und § 4.5 nachgezogen)
- **Titel, Firma, Orte, Vergütung und Homeoffice stehen schon in der Suche.** Details werden trotzdem für jede neue Anzeige geholt, für Beschreibung und Vermittler-Flags.
- **Vermittler-Flags aus den Details** (`istArbeitnehmerUeberlassung`, `istPrivateArbeitsvermittlung`) machen eine Anzeige zur Vermittlerstelle, zusätzlich zum Ausschluss über die Abfrage (`zeitarbeit=false&pav=false`).
- **Das Gehalt kommt aus den strukturierten Feldern**, kein Regex. Bei einer Spanne zählt gegen das Mindestgehalt der obere Wert. Stundenlöhne werden mit × 40 h × 52 Wochen aufs Jahr hochgerechnet und so gekennzeichnet. Ein künftiges `MONATSGEHALT` oder andere unbekannte Werte ergeben „unbekannt“, bis sie geprüft sind (`App\Service\Ba\BaGehalt`).
- **Homeoffice lässt sich nicht per Abfrage filtern**, weil `arbeitszeit=ho` nichts liefert. Abgefragt wird ohne Homeoffice-Filter; `homeofficemoeglich: true` ergibt „Homeoffice möglich“, sonst ist das Arbeitsmodell unbekannt. `nur remote` fragt deutschlandweit ab (ohne `wo`/`umkreis`), begrenzt durch das Seitenlimit.
- **Keine Branche** in Suche und Details, nur als Facette mit Zahlencodes. Bei BA-Anzeigen ist die Branche unbekannt und schließt nicht aus.
- **Inkrementelle Abfragen sehen alte Anzeigen nie wieder.** Ob eine Anzeige verschwunden ist, zeigt nur der wöchentliche Voll-Abgleich ohne Datumsgrenze. Hat eine Abfrage mehr als 10.000 Treffer, wird sie dafür in Teilabfragen aufgeteilt (siehe „Facetten zum Aufteilen“, `App\Service\Ba\BaAufteilung`).
- Mehrere Orte pro Anzeige liefert die BA direkt (`stellenlokationen[]`), samt Koordinaten (fehlen sie, geocodiert der Abruf den Ort in Deutschland, siehe „Geocoding“, #245). Die Suche mit `wo` enthält davon nur die Orte im Umkreis, die Details alle (z. B. 1 von 9 bei `10001-1004048536-S`); die Orte kommen deshalb aus den Details.
- `externeURL` fehlt in allen gespeicherten Anzeigen. Ohne sie verlinkt der Jobfinder die Anzeige in der Jobbörse: `https://www.arbeitsagentur.de/jobsuche/jobdetail/<referenznummer>`.
- `datumErsteVeroeffentlichung` und `veroeffentlichungszeitraum.von` können auseinanderliegen (wieder veröffentlichte Anzeige, z. B. 28.10. und 12.11.); als Veröffentlichungsdatum zählt die erste Veröffentlichung.
- `allianzpartnerName`/`allianzpartnerUrl` nennen die Börse, von der die Anzeige stammt (Hinweis auf Duplikate); bei direkt bei der BA eingestellten Anzeigen steht dort „arbeitsagentur.de“.
- **Rohdaten:** `{"suche": <Eintrag aus `ergebnisliste`>, "details": <Antwort der Details>}`; bei einer bekannten Anzeige, für die keine Details geholt werden, nur `{"suche": …}`, die gespeicherten Details bleiben durch das Ersetzen auf oberster Ebene erhalten. `App\Service\Ba\BaAnzeigeNeuLesen` (Trennen) gibt beides an `BaNormalisierung` (Details nur, falls vorhanden) und geocodiert die Orte ohne Koordinaten wie der Abruf in Deutschland (`BaOrte`, Suchreihenfolge aus „Geocoding“); scheitert das technisch, bleiben sie vorerst ohne Koordinaten. Ohne `suche` oder bei unbrauchbarer Anzeige liest er nichts.

## Adzuna (offizielle API, nicht eingebunden)

**Nicht eingebunden:** Der PO hat am 22.12.2026 entschieden, nur kostenlose Quellen einzubinden (#236, Konzept § 4.3). Geprüft am selben Tag:
- **Kontingent:** Nach der Registrierung gibt es ohne hinterlegte Karte nur 25 Testabfragen insgesamt, danach nur mit Tarif (5.000 oder 20.000 Calls im Monat). Die Preise haben wir nicht nachgesehen.
- **Lizenz:** Laut [Nutzungsbedingungen](https://developer.adzuna.com/docs/terms_of_service) braucht eine kommerzielle Lizenz, wer Anzeigen hinter einem Login zeigt oder Zahlen aus den Anzeigen veröffentlicht. Kostenlos sind die eigene Jobsuche und das Zeigen auf einer öffentlich zugänglichen Seite mit Kennzeichnung.

Der Rest des Abschnitts beschreibt die API und den Messbefehl, der noch im Code ist, aber nicht ausgeführt wird.

**Zugang:** `app_id` + `app_key` als Query-Parameter, kostenlose Registrierung. Deutschland ist mit dem Ländercode `de` abgedeckt. Doku: https://developer.adzuna.com/docs/search

**Suchparameter:** `what`, `what_exclude`, `where`, `salary_min`, `full_time`, `permanent`, `results_per_page`, `sort_by` (weitere laut interaktiver Doku, z. B. Umkreis und Alter)

**Ergebnisfelder:** `id`, `title`, `description` (**nur Ausschnitt**), `company.display_name`, `location.display_name`, `location.area[]`, `latitude`, `longitude`, `salary_min`, `salary_max`, **`salary_is_predicted`**, `contract_type`, `contract_time`, `category`, `created`, `redirect_url`

**Folgen**
- **Adzuna schätzt Gehälter.** Ist `salary_is_predicted = 1`, ist das laut Glossar *kein* Gehalt und wird verworfen.
- Die Beschreibung ist nur ein Ausschnitt, deshalb bekommt die Bewertung `datengrundlage: duenn` (wie bei Alert-Mails).
- Kein Remote-Feld und kein Vermittler-Flag, also nur Textmuster.
- Adzuna aggregiert andere Börsen, es wird also viele Überschneidungen mit der BA geben.

**Messung vor dem Einbau** (vom PO am 18.12.2026 entschieden, seit dem 22.12.2026 entfallen): Ein Messbefehl fragt Adzuna für alle aktiven Suchprofile ab, eine Abfrage je (Suchprofil, Keyword) mit `what`, `where` (Wohnort), `distance` (Umkreis), `max_days_old=30`, eine Seite mit `results_per_page=50`; identische Abfragen zusammengelegt, höchstens 25 Calls je Aufruf (einstellbar). Er zählt, was neu wäre, und speichert nichts. Danach entscheidet der PO über den Einbau. Vorher nennt die Datenschutzerklärung Adzuna, weil Keywords und Wohnorte aller Jobsuchenden dorthin gehen.

**Messbefehl** `app:adzuna:messen` (#235): Abruf über `HttpAdzunaSuche` (Interface `AdzunaSuche`), `GET https://api.adzuna.com/v1/api/jobs/de/search/1` mit `app_id`, `app_key`, den Suchparametern oben und `content-type=application/json`. Die Abfragen sind die des BA-Laufs ohne Vermittlerausschluss (dafür hat Adzuna keinen Parameter); „nur remote“ und ein nicht gefundener Wohnort fragen ohne `where` und `distance` ab. Zugang aus `ADZUNA_APP_ID` und `ADZUNA_APP_KEY` (nur `.env.local`, auf dem Server per `bin/wizard-server.sh`); weil beide in der URL stehen, maskiert `AdzunaZugangMaskierenProcessor` sie in jedem Log-Eintrag (auch im Kanal `http_client`), und der Befehl zeigt Fehlermeldungen des HTTP-Clients, die die URL nennen, nur maskiert (`AdzunaZugangMaskierer`). Zwischen zwei Anfragen liegen mindestens 3 Sekunden (`ADZUNA_ABSTAND_SEKUNDEN`), weil die Limits je Minute noch nicht bestätigt sind. HTTP 401 oder 403 bricht die Messung ab (Zugang abgelehnt), andere Fehler zählen als verbrauchter Call einer gescheiterten Abfrage. Titel und Firma liest der Befehl ohne HTML (Adzuna hebt laut Doku das Suchwort mit `<strong>` hervor) und bildet daraus den Fingerprint (Konzept § 4.4 Punkt 2); `salary_is_predicted` kommt als Zeichenkette `"0"`/`"1"`. Diese Angaben stammen aus der Doku und sind nicht an echten Antworten geprüft (siehe „Noch nicht verifiziert“).

## Arbeitnow (offene API)

**Zugang:** `GET https://www.arbeitnow.com/api/job-board-api`, kein Key, **keine dokumentierten Filterparameter**. Es ist ein kompletter Feed mit Seiten.

**Felder pro Anzeige:** `slug`, `company_name`, `title`, `description` (HTML), `remote` (bool), `url`, `tags[]`, `job_types[]`, `location` (Freitext), `created_at` (Unix-Zeit)

**Stichprobe vom 18.12.2026** (aus einer Cloud-Sitzung, vor der Planung von M5, #230):
- **Umfang:** 300 Anzeigen je Seite, rund 2 MB je Seite. Der Feed wird stündlich aktualisiert, etwa 600–800 neue Anzeigen am Tag.
- **Seiten und Ende:** Der ganze Feed endet zwischen Seite 25 und 30 und reicht nur etwa eine Woche zurück. Die Seitengrößen schwanken (300, 168, 150, 50).
- **Sortierung:** nach `created_at`, aber nicht streng; eine Seite kann einzelne ältere Anzeigen enthalten als die nächste.
- **Orte:** vor allem London, Berlin, Paris, Zürich, München. Etwa ein Viertel der Anzeigen ist deutschsprachig; 92 von 1.500 sind remote, 61 von 1.500 haben keinen Ort (keine davon remote), rund 240 von 1.500 nennen ein Gehalt im Text.
- **Profil des PO** (Kleinstadt in Oberbayern, 40 km, PHP/JavaScript): im Umkreis 0 Anzeigen, rund 5 in der nächsten Großstadt (knapp außerhalb des Umkreises), rund 6 remote (meist Freelance, Drupal).
- **Nutzungsbedingungen** laut API-Antwort: kostenlos, „please do not abuse“, ein Link zurück ist erwünscht, für kommerzielle Nutzung Kontakt aufnehmen.
- **Erreichbarkeit:** `www.arbeitnow.com`, `arbeitnow.com` und `api.adzuna.com` sind seit 18.12.2026 in der Cloud-Umgebung „Default“ erlaubt; echte Testdaten lassen sich dort speichern. `rest.arbeitsagentur.de` ist dort nicht erlaubt.

**Folgen** (Regeln in Konzept § 4.3, vom PO am 18.12.2026 entschieden)
- Suchprofile lassen sich nicht in eine Abfrage übersetzen. Wir holen die neuesten Seiten und filtern lokal: übernommen wird nur, was zu einem Keyword eines aktiven Suchprofils passt.
- **Abbruch:** sobald alle Anzeigen einer Seite älter sind als der Start des letzten erfolgreichen Laufs minus 1 Tag (Puffer für die nicht strenge Sortierung) oder beim Seitenlimit (Standard 10 Seiten, etwa 20 MB). „Nur bekannte `slug`s“ taugt nicht als Abbruch, weil nicht passende Anzeigen nicht gespeichert werden.
- **Kein Voll-Abgleich:** Anzeigen fallen nach etwa einer Woche aus dem Feed, egal ob die Stelle besetzt ist. Eine Anzeige gilt deshalb 30 Tage nach ihrem ersten Erscheinen als verschwunden (einstellbar über `ARBEITNOW_LAUFZEIT_TAGE`, geprüft einmal am Tag ohne Abfrage an Arbeitnow, #232); taucht sie danach wieder auf, beginnt die Laufzeit neu.
- **Keine Koordinaten**, nur Ortsnamen, also brauchen wir Geocoding, weltweit (siehe „Geocoding“). Anzeigen ohne Ort werden verworfen, außer sie sind remote.
- Kein Gehaltsfeld, Gehalt steht höchstens im Text (nur zur Anzeige).
- `description` ist HTML und wird beim Normalisieren in Markdown umgewandelt.
- `remote` ist ein echtes Feld, die einzige Quelle mit expliziter Remote-Angabe.
- Antworten sind groß (rund 2 MB je Seite), daher ein Seitenlimit je Lauf. User-Agent wie bei Nominatim aus der Konfiguration.
- **Rohdaten und Leser** (siehe „Für jeden automatischen Quellen-Adapter“): Die Anzeige speichert ihren Eintrag aus dem Feed samt `description` (HTML), `location`, `remote` und `tags`, und der Adapter bringt einen `AnzeigeNeuLesen`-Leser für die Quelle mit, der daraus wie beim Einsammeln normalisiert (#231). Ohne ihn lehnt das Trennen an Stellen mit Arbeitnow-Anzeigen ab.

Umsetzung (#231):
- Anfrage: `GET https://www.arbeitnow.com/api/job-board-api?page=<n>`, User-Agent aus `NOMINATIM_USER_AGENT`, Timeout 30 s je Seite. Ausgewertet wird die Liste `data`; fehlt sie, ist die Antwort kein JSON oder kommt ein HTTP-Fehlerstatus, bricht der Lauf mit Fehler ab.
- Höchstens `ARBEITNOW_SEITENLIMIT` Seiten je Lauf (Standard 10). Keine eigene Drossel: Ein Lauf ruft die Seiten nacheinander ab, 2× täglich.
- `location` wird an „;“ getrennt, jeder Teil getrimmt, doppelte zählen einmal. Ohne Ort und nicht remote, ohne `slug`, `company_name` oder `title` oder mit einem `slug` oder Teil von `location` über 255 Zeichen (Länge von `Anzeige.externeId` und `StellenOrt.label`) zählt die Anzeige als übersprungen; ein zu langer Wert bricht so nicht den ganzen Lauf beim Speichern ab.
- Die Beschreibung wird mit derselben Umwandlung wie bei „Stelle per URL“ (`Seitentext`) Markdown: Überschriften und Listen bleiben, Skripte und Stile fallen weg. `created_at` (Unix-Zeit) wird das Veröffentlichungsdatum.
- **Echte Antworten** vom 19.12.2026 liegen anonymisiert unter `tests/Fixtures/arbeitnow/`: `seite-1.json` (erste Seite, auf 13 von 300 Anzeigen gekürzt: deutsche, ausländische, remote, ohne Ort) und `leer.json` (`page=100`, hinter dem Ende: `data` ist eine leere Liste, `links.next` und `meta.from` sind `null`, HTTP 200). Feed, Normalisieren und Lauf sind auch dagegen getestet; ein Lauf auf dem Server steht noch aus.
- **Als Entitäten kodiertes HTML:** 35 von 300 Anzeigen der ersten Seite (oft von Greenhouse, z. B. alle ohne Ort) liefern `description` noch einmal kodiert (`&lt;div class=&quot;…`), dahinter einen echten Absatz von Arbeitnow (`<p>Find … on Arbeitnow</p>`). Beginnt die Beschreibung mit `&lt;`, wird sie vor der Umwandlung einmal dekodiert; anderes HTML bleibt, wie es ist.
- Mailadressen hat Arbeitnow in den Beschreibungen schon durch `-----` ersetzt. `location` ist Freitext auch für Remote-Anzeigen („Remote“, „Homeoffice“, „Remote job“, „Poste à distance“). Solche Teile (ganzer Teil, ohne Groß/klein, auch „Home Office“, „Fully Remote“, „100% Remote“, „Remote (EU)“, „Work from home“, „Anywhere“, „Télétravail“, „Mobiles Arbeiten“) sind kein Ort und werden nicht geocodiert; nennt `location` nur sie und ist `remote` nicht `true`, zählt die Anzeige als ohne Ort und übersprungen (vom PO am 19.12.2026 entschieden, PR #238).
- Scheitert das Geocoding eines Orts technisch, wird eine Anzeige, die nicht remote ist, zurückgestellt (nicht übernommen, als übersprungen gezählt); der Lauf endet mit Fehler, damit der nächste sie erneut liest (Konzept § 4.3, vom PO am 19.12.2026 entschieden, PR #238).
- Leser fürs Trennen: `ArbeitnowAnzeigeNeuLesen` normalisiert `rohdaten.eintrag` mit `ArbeitnowNormalisierung` und geocodiert die Orte weltweit wie der Lauf (`ArbeitnowOrte`, dieselben Einträge im Ortscache). Unbrauchbare Rohdaten oder technisch gescheitertes Geocoding einer Anzeige, die nicht remote ist, ergeben nichts; das Trennen lehnt dann mit Meldung ab.

## Geocoding: Nominatim (OpenStreetMap)

Arbeitnow, Alert-Mails, manuelle Anzeigen, Suchorte und der Wohnort liefern nur Ortsnamen oder PLZ. Entschieden: Nominatim.
- Höchstens 1 Anfrage pro Sekunde, Ergebnisse dauerhaft cachen (`Ortscache`)
- Laut Nutzungsrichtlinie ist ein identifizierender User-Agent Pflicht (App-Name + Kontakt). Vor der Umsetzung die aktuelle Richtlinie prüfen: https://operations.osmfoundation.org/policies/nominatim/
- Kein Treffer → Ort ohne Koordinaten, die Entfernung ist dann unbekannt und schließt nicht aus
- **Orte ohne Koordinaten** (#245, Konzept § 4.3, § 4.5): BA-Orte, die die BA ohne Koordinaten liefert, werden beim Abruf in Deutschland gesucht, mit PLZ erst „PLZ Ort“, ohne Treffer dann nur die PLZ, dann nur der Ortsname; ohne PLZ nur der Ortsname (`Ortssuche`). Der erste Treffer zählt; ein technischer Fehler beendet die Suche (keine gröbere Suche danach), die Anzeige wird trotzdem ohne Koordinaten übernommen.
- **Nachholen** (#245): Ein täglicher Job (`Ortsnachholung`, sofort per `app:orte:nachholen`) sucht alle gespeicherten Orte ohne Koordinaten nach derselben Reihenfolge in Deutschland, Orte, die nur Arbeitnow-Anzeigen nennen, weltweit nur nach dem Ortsnamen. Derselbe Ort (Label, PLZ, Suche) an mehreren Stellen wird einmal gesucht. Orte, deren Anfragen der Ortscache schon alle mit „kein Treffer“ beantwortet, fragt er nicht erneut an. Höchstens `GEOCODING_NACHHOLEN_LIMIT` Orte je Lauf (Standard 500) bekommen eine Anfrage; Orte, die der Ortscache ganz beantwortet, zählen nicht mit. Weil jede Anfrage über die gemeinsame Drossel geht, braucht ein Lauf mit 500 Orten mindestens 500 s, mit PLZ und ohne Treffer bis zu dreimal so lange. Das Limit begrenzt nur die Anfragen; Anzeigen samt Rohdaten liest der Job nur für Orte von Stellen aus Arbeitnow und einer anderen Quelle, und dort nicht, wenn der Ortscache den Ort in Deutschland und weltweit ganz mit „kein Treffer“ beantwortet.
- **Weltweit nur für Arbeitnow** (vom PO am 18.12.2026 entschieden, Konzept § 4.3): Orte von Arbeitnow-Anzeigen werden ohne `countrycodes=de` gesucht, mit eigenem Eintrag im Ortscache (getrennt von der Suche in Deutschland). Manuelle Anzeigen, der Wohnort und später die Alert-Mails suchen weiter nur in Deutschland. Umgesetzt mit #231: `Geocoder::geocode($ort, weltweit: true)`; der Cache-Schlüssel der weltweiten Suche trägt das Präfix `weltweit:` (z. B. `weltweit:london`), sonst gelten dieselben Regeln (Drossel, kein Treffer wird gecacht, Fehler nicht).

Umsetzung (#3):
- Anfrage: `GET https://nominatim.openstreetmap.org/search?q=<ort>&format=jsonv2&countrycodes=de&limit=1`, `Accept-Language: de`, Timeout 10 s. Ausgewertet werden nur `lat` und `lon` des ersten Treffers.
- User-Agent aus `NOMINATIM_USER_AGENT`. `.env` setzt App-Name und Repo-URL; die eigene Kontaktadresse gehört in `.env.local`.
- Cache-Schlüssel ist die Anfrage getrimmt, mit zusammengefasstem Leerraum und kleingeschrieben („ PENZBERG “ = „penzberg“).
- „Kein Treffer“ (leere Liste) wird dauerhaft gecacht. Technische Fehler (Netz, HTTP-Fehlerstatus wie 429/5xx, kaputte oder unerwartete Antwort) ergeben ebenfalls „unbekannt“, werden aber nicht gecacht, damit der nächste Aufruf es erneut versucht.
- Die Drossel gilt über alle Prozesse (#143): Jede Anfrage reserviert ihren Zeitpunkt atomar in der Tabelle `drosselstand` und wartet bis dahin, sodass app-Anfragen, Worker, Scheduler und Befehle zusammen höchstens 1 Anfrage/s stellen. Warten auf die Freigabe und Anfrage zusammen bleiben im bisherigen Timeout von 10 s: Die gewartete Zeit geht vom HTTP-Timeout ab (`timeout` und `max_duration`). Liegt die nächste Freigabe mehr als 5 s entfernt oder scheitert die Reservierung (z. B. Datenbank nicht erreichbar), wird nicht angefragt; das Ergebnis ist „unbekannt“ wie bei einem technischen Fehler (nicht gecacht, Warnung im Log).
- Zum Ausprobieren: `bin/console app:geocode "<ort>"`
- Live geprüft am 23.11.2026: Fixtures unter `tests/Fixtures/nominatim/` sind echte Antworten (Penzberg, 82377, kein Treffer). `lat`/`lon` kommen als Strings, „kein Treffer“ ist eine leere Liste mit HTTP 200.

## Manuell: Stelle per URL (beliebige Seiten)

Der Jobsuchende gibt den Link zu einer Anzeige auf irgendeiner Seite an (Karriereseite einer Firma, Jobbörse). Es gibt keine Schnittstelle und kein festes Format; der Server ruft die Seite einmal ab und macht aus dem HTML lesbaren Text (Konzept § 4.3 „Manuell“, #93).
- **Limits (unsere):** nur `http`/`https`, keine privaten, lokalen oder Link-local-Adressen (auch nicht nach DNS-Auflösung oder Weiterleitung), höchstens 5 Weiterleitungen, 2 MB und 10 s für alles zusammen, Namensauflösung und Weiterleitungen eingeschlossen. Den Namen löst der Abruf vor jeder Anfrage selbst auf (`getent ahosts` in einem eigenen Prozess, der nach der Restzeit beendet wird) und gibt die Adresse dem Client mit; PHPs eigene Namensauflösung hat kein Zeitlimit. Höchstens 5 Abrufe pro Minute je Jobsuchendem (Rate-Limiter `url_abruf`, vom PO am 11.12.2026 entschieden). Erlaubt sind `text/html`, `application/xhtml+xml`, `text/plain` und Antworten ohne Content-Type.
- **Log:** Ein gescheiterter Abruf steht im Log vom Link nur mit dem Host, ohne Schema, Zugangsdaten, Port, Pfad, Query-String und Fragment (dort können personenbezogene Angaben oder Tokens stehen, etwa die Mailadresse aus einem Job-Alert), und mit der Meldung für den Jobsuchenden statt der des HTTP-Clients.
- **User-Agent:** `Mozilla/5.0 (compatible; Jobfinder/0.1)`, dazu `Accept-Language: de-DE`. Er nennt nur den Namen der Anwendung, kein Konto, kein Repo und keine Kontaktadresse des Betreibers, weil er an beliebige fremde Server geht. Manche Seiten lehnen Abrufe ohne Browser ab; dann bleibt das Einfügen als Text.
- **Eigenheiten:** Viele Jobbörsen laden die Anzeige erst per JavaScript (die BA-Jobbörse z. B. ist eine Single-Page-App), der Abruf sieht dann nur das leere Gerüst: „kaum Text“ (unter 200 Zeichen), die Seite bietet das Einfügen als Text an (ohne gültigen API-Key: in die Beschreibung des Formulars). Ältere Seiten nennen ihren Zeichensatz (z. B. ISO-8859-1) nur im Header oder im `meta`-Tag.
- **Nicht genutzt:** strukturierte Daten im JSON-LD (`JobPosting`), die viele Karriereseiten mitliefern, auch wenn der sichtbare Text fehlt.
- **Noch nicht live geprüft:** Die Testdaten in `tests/Fixtures/manuell/` sind nachgebaute Seiten (Karriereseite, ältere Jobbörse in ISO-8859-1, Seite nur mit JavaScript); aus der Umgebung von #93 war keine echte Anzeigen-Seite erreichbar. Der PO hat die nachgebauten Testdaten am 11.12.2026 akzeptiert und probiert nach dem Merge zwei echte Anzeigen auf dem Server aus (#144).

## Noch nicht verifiziert

Die BA ist live geprüft (siehe oben). Die Antworten der anderen Quellen werden in ihrem jeweiligen Meilenstein gespeichert, ebenso echte Alert-Mails (StepStone, LinkedIn, Indeed). Besonders zu prüfen:
- BA: gültige Werte für den Parameter `homeoffice`, Bedeutung der `branche`-Codes
- Parameter bei Adzuna für `de`; Antwortformat (`count`, `results`, `<strong>` in Titel und Beschreibung, `salary_is_predicted` als `"0"`/`"1"`, Fehler bei falschem Key). Die Testdaten in `tests/Fixtures/adzuna/` sind nach der Doku nachgebaut (#235); der PO hat das am 19.12.2026 akzeptiert. Weil Adzuna nicht eingebunden wird (#236), bleibt das ungeprüft
- Arbeitnow: Seitenaufbau und Sortierung sind per Stichprobe vom 18.12.2026 erfasst, echte Antworten vom 19.12.2026 liegen als Testdaten vor (siehe „Arbeitnow“, Umsetzung); ein Lauf auf dem Server steht noch aus
