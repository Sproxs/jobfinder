# Testdaten für #299: Bewerbungsadresse im Anzeigentext

17 echte Detailantworten der Arbeitsagentur (`/pc/v4/jobdetails/…`), abgerufen am 29.12.2026 (Berliner Zeit), anonymisiert. Herausgesucht aus 599 Anzeigen: 226 aus der IT (Suche wie in der Stichprobe vom 28.12.2026) und 373 aus anderen Berufen, weil in den IT-Anzeigen keine Freemail-Adresse vorkam.

Die Spalte „Was drinsteht“ beschreibt den Text. Der Fall ist beim Lesen zugeordnet; welche Einordnung der Code liefern soll, legen Issue und Konzept fest.

| Datei | Fall | Was drinsteht |
|---|---|---|
| `bewerben-1.json` | zum Bewerben | „Ihre Bewerbung per Mail an bewerbung@“ |
| `bewerben-2.json` | zum Bewerben | „senden Sie uns Ihre Unterlagen … an **bewerbung@**“, fett |
| `bewerben-3.json` | zum Bewerben, dazu anderer Zweck | e.muster@ nur für Rückfragen, jobs@ für die Bewerbung, im selben Absatz |
| `bewerben-4-at.json` | zum Bewerben, Schreibweise „(at)“ | „bewerben Sie per Email bei unserem Personalleiter …“, Adresse „erika.muster(at)…“ erst nach einem Absatz |
| `anderer-zweck-1.json` | info@ im Firmenblock, dazu bewerbung@ | bewerbung@ im Satz, info@ unter Anschrift und Telefon |
| `anderer-zweck-2-at.json` | info(at) im Firmenblock, dazu bewerbung@ | info als „(at)“ mit leerem Linkziel `https://`, bewerbung@ mit Linkziel `https://mailto:…` (so im Original) |
| `anderer-zweck-3.json` | info@ unter „Kontakt“, dazu jobs@ | jobs@ zum Bewerben oder Online-Formular, info@ für „Was können wir für Sie tun?“ |
| `unklar-1.json` | unklar | „Melde dich gerne bei uns!“, dann Telefon und info@ |
| `unklar-2.json` | unklar | „Kontakt“, Name, recruiting@, ohne Satz zum Bewerben |
| `unklar-3.json` | unklar | „Bewirb dich gerne online“ mit Link; bewerbung@ steht nur im Firmenblock |
| `freemail-1.json` | Freemail, zum Bewerben | outlook.at |
| `freemail-2.json` | Freemail, zum Bewerben | gmail.com, im selben Satz auch telefonisch |
| `freemail-3-unklar.json` | Freemail im Firmenblock | „Dann bewirb Dich jetzt bei uns:“, dann Anschrift, Telefon, gmx.at |
| `freemail-4-linkziel.json` | Sonderfall | Angezeigt wird info@ der Firma, das Linkziel ist eine andere Adresse bei gmx.de (so im Original) |
| `portal-1.json` | nur Portal, keine Adresse | „nur noch über unser Bewerberportal und nicht mehr per Post/E-Mail“ |
| `portal-2-rueckfragen.json` | nur Portal, Adresse für Rückfragen | „Rückfragen … recruiting@ … Bitte bewirb dich ausschließlich über unser Jobportal“ |
| `portal-3.json` | nur Portal, Adresse für Rückfragen | „Für inhaltliche Fragen … <muster@…>“, „**ausschließlich** über unser … Bewerbungsportal“ |

**Nicht gefunden:** eine Anzeige mit einer Datenschutz-Adresse (datenschutz@, privacy@, dsb@). In allen 599 Anzeigen kam keine vor; dafür bleibt ein nachgebauter Satz.

## Was ersetzt ist
- Firmen, Personen, Straßen, Postleitzahlen, Orte, Koordinaten, Telefonnummern, Links, Referenznummern, Kundennummer-Hash. Region und Datumsangaben sind echt.
- Domains: `example.org`, für fremde Seiten `example.net`. Lokalteile wie bewerbung@, jobs@, info@ sind echt, Namen darin ersetzt.
- Freemail-Domains sind echt, sonst ginge der Fall verloren. Die Lokalteile sind erfunden und enthalten „nicht-echt“.
- `portal-2-rueckfragen.json` und `portal-3.json`: Einleitung neutral neu geschrieben, bei `portal-2` fehlt außerdem der Abschnitt zum Angebot, weil sie die Firma verraten hätten. Der Wortlaut um Adresse und Portal ist unverändert.

## Verwendung
`BewerbungsadresssucheTest::testEchteAnzeigen` prüft jede Datei: welche Adressen gefunden werden, wie sie eingeordnet sind und welcher Stand sich ergibt. Wo die Einordnung des Codes von der Spalte „Fall“ abweicht, steht das im Test (etwa `freemail-4-linkziel.json`: zwei verschiedene Adressen zum Bewerben, also mehrdeutig, nur vorbereiten).

`App\Service\Testdaten\Anonymisierung` würde hier nur noch die Mailadressen ersetzen (geprüft). Diese Dateien deshalb nicht durch sie laufen lassen und nicht nach `tests/Fixtures/ba/` legen, sonst schlägt `BaFixturesTest::testIstAnonymisiert` fehl.
