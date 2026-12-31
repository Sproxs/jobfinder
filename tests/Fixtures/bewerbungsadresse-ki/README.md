# Testdaten für #326: Die KI liest den Anzeigentext

Anzeigentexte der drei typischen Fehlschläge der festen Regeln aus #299, wie sie die Messung vom 31.12.2026 nannte (Regeln erkannten 17 von 192 Adressen, rund 20 weitere standen klar im Text). In allen steht die Bewerbungsadresse klar im Text, die Regeln ordnen sie aber nur als „unklar“ ein.

| Datei | Fehlschlag | Herkunft | Warum die Regeln sie nicht erkennen |
|---|---|---|---|
| `../bewerbungsadresse/freemail-3-unklar.json` | Adresse nach der Anschrift | echte BA-Anzeige, anonymisiert (#299, README dort) | „Dann bewirb Dich jetzt bei uns:“ steht über Anschrift und Telefon; zum Satz der Adresse gehört nur „E-Mail:“ in ihrer eigenen Zeile. |
| `schick-uns-eine-mail.json` | „Schick uns eine E-Mail an … mit deinem Lebenslauf“ | echte BA-Anzeige, anonymisiert (#326) | Unter „So bewirbst du dich“ steht „Schick uns eine E-Mail an jobs@… mit:“; der Lebenslauf kommt erst als erster Punkt der Liste darunter, im Satz der Adresse steht kein Bezug auf Bewerbung oder Unterlagen. |
| `rueckfragen-und-bewerbungen.json` | „Rückfragen und Bewerbungen an“ | echte BA-Anzeige, anonymisiert (#326) | „Rückfragen und Bewerbungen an“ steht mit dem Verein in einer Zeile; Name, Anschrift, Telefon und „Mail: muster@…“ folgen je in einem eigenen, weit eingerückten Absatz (so im Original). |

Die beiden Anzeigen aus #326 sind echte Detailantworten der Arbeitsagentur (`/pc/v4/jobdetails/…`), abgerufen am 31.12.2026 und herausgesucht aus den 192 Anzeigen der Messung vom selben Tag. Der Anzeigentext steht in `stellenangebotsBeschreibung`.

**Was ersetzt ist:** Firmen, Personen, Straßen, Postleitzahlen, Orte, Koordinaten, Telefonnummern, Links, Referenznummern, Kundennummer-Hash; Domain `example.org`. Region und Datumsangaben sind echt, die Uhrzeit im Änderungsdatum ist auf 00:00 gesetzt. `arbeitsagentur.de` und `ams.at` (Partnerangabe, bei `externeURL` mit erfundener Kennung) wurden stehen gelassen wie bei #299. Der Lokalteil `jobs@` ist echt, der Name in der anderen Adresse ist ersetzt. In `rueckfragen-und-bewerbungen.json` sind Einleitung und Beschreibung des Hauses gekürzt und neutral neu geschrieben (dabei fehlen der Hinweis zur Anerkennung von Abschlüssen und drei Beispiele bei den Aufgaben), in `schick-uns-eine-mail.json` ist der Name des Produkts ersetzt und zwei Halbsätze zu Projekten der Firma sind gestrichen, jeweils weil sie die Firma verraten hätten. Der Wortlaut um die Adresse ist bis auf die ersetzten Angaben unverändert.

Wie bei #299 liegen sie nicht unter `tests/Fixtures/ba/` und laufen nicht durch `App\Service\Testdaten\Anonymisierung`, sonst schlägt `BaFixturesTest::testIstAnonymisiert` fehl.

## Verwendung
`TextlesungFixturesTest` prüft je Text, dass die festen Regeln keine Bewerbungsadresse erkennen, und dass mit der Antwort einer KI (Attrappe) die Adresse als Bewerbungsadresse gilt, kenntlich als Wahl der KI und mit ihrer Zeile als Fundstelle. Die Prüfung mit dem echten Claude-Abo an diesen Texten steht im PR zu #326 bzw. in `PROGRESS.md`.
