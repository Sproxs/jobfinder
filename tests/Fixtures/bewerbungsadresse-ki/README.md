# Testdaten für #326: Die KI liest den Anzeigentext

Drei Anzeigentexte der typischen Fehlschläge der festen Regeln aus #299, wie sie die Messung vom 31.12.2026 nannte (Regeln erkannten 17 von 192 Adressen, rund 20 weitere standen klar im Text). In allen drei steht die Bewerbungsadresse klar im Text, die Regeln ordnen sie aber nur als „unklar“ ein.

| Datei | Fehlschlag | Warum die Regeln sie nicht erkennen |
|---|---|---|
| `adresse-nach-anschrift.md` | Adresse nach der Anschrift | Die Aufforderung „richten Sie bitte an:“ steht vier Zeilen über der Adresse; zum Satz der Adresse gehört nur ihre eigene Zeile. |
| `schick-uns-eine-mail.md` | „Schick uns eine E-Mail an … mit deinem Lebenslauf“ | Im selben Satz stehen „kein“ und „Online-Formular“: Verneinung und anderer Weg. |
| `rueckfragen-und-bewerbungen.md` | „Rückfragen und Bewerbungen an“ | Zwischen der Zeile mit der Aufforderung und der Adresse stehen Name, Rolle und Telefon. |

**Nachgebaut, nicht abgerufen:** Die Texte sind im Stil echter BA-Anzeigen nachgebaut, mit dem Wortlaut der Fehlschläge um die Adresse. Echte Anzeigen ließen sich in der Sitzung zu #326 nicht abrufen (die Schnittstelle der BA war aus der Cloud-Sitzung nicht erreichbar). Firmen, Personen, Anschriften, Telefonnummern und Domains sind erfunden (`example.org`, Erika Muster, 00000 Musterstadt).

## Verwendung
`TextlesungFixturesTest` prüft je Datei, dass die festen Regeln keine Bewerbungsadresse erkennen, und dass mit der Antwort einer KI (Attrappe) die Adresse als Bewerbungsadresse gilt, kenntlich als Wahl der KI und mit ihrer Zeile als Fundstelle. Die Prüfung mit dem echten Claude-Abo an diesen Texten steht im PR zu #326 bzw. in `PROGRESS.md`.
