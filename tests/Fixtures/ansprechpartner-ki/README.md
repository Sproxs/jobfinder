# Testdaten für #331: Die KI liest den Ansprechpartner aus der Anzeige

Anzeigentexte je Fall aus dem Abnahmekriterium. Drei davon liegen schon als echte, anonymisierte BA-Anzeigen für #299 und #326 vor und werden nur mitbenutzt; der Text mit mehreren Personen ist aus einer davon abgeleitet.

| Datei | Fall | Was drinsteht |
|---|---|---|
| `../bewerbungsadresse-ki/rueckfragen-und-bewerbungen.json` | Recruiting-Kontakt | echte BA-Anzeige, anonymisiert (#326): „Rückfragen und Bewerbungen an“, dann Name, Anschrift, Telefon und Mail einer Person |
| `../bewerbungsadresse/unklar-3.json` | nur fachlicher Kontakt | echte BA-Anzeige, anonymisiert (#299): „Fragen zu dieser Position beantwortet dir gerne:“, Name, „Einrichtungsleitung“, Telefon; beworben wird online |
| `mehrere-personen.json` | mehrere Personen | abgeleitet aus `../bewerbungsadresse/portal-3.json` (echte BA-Anzeige, anonymisiert, #299): Dort steht nur „Für inhaltliche Fragen steht Ihnen **Herr Muster** …“. **Nachgebaut** sind die beiden Absätze danach: eine Person der Personalabteilung für das Bewerbungsverfahren und eine Ansprechperson der Schwerbehindertenvertretung (zählt nach F11 nicht). |
| `../bewerbungsadresse-ki/schick-uns-eine-mail.json` | ohne Person | echte BA-Anzeige, anonymisiert (#326): nur „Schick uns eine E-Mail an jobs@…“, keine Person |

**Warum nachgebaut:** In den 17 + 2 echten Anzeigen aus #299 und #326 nennt keine mehrere Personen, und aus der Cloud-Sitzung von #331 war die Jobbörse der BA nicht erreichbar (`rest.arbeitsagentur.de` gesperrt). Die nachgebauten Absätze enthalten nur erfundene Namen, Nummern aus Nullen und Adressen unter `example.org`.

Anonymisiert ist wie in den README-Dateien dort beschrieben: Firmen, Personen, Straßen, Postleitzahlen, Orte, Telefonnummern, Links und Referenznummern ersetzt, Domain `example.org`.

## Verwendung
`AnsprechpartnerFixturesTest` gibt je Text die Antwort, die eine KI geben sollte (Attrappe, ohne Netz), und prüft, was der Jobfinder übernimmt: nur Personen, deren Name wörtlich im Text steht, E-Mail und Telefon nur aus dem Text, keine Schwerbehindertenvertretung, höchstens 3. Die Prüfung mit dem echten Claude-Abo an diesen Texten steht als offen in `PROGRESS.md`.
