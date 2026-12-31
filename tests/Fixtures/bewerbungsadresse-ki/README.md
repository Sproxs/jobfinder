# Testdaten für #326: Die KI liest den Anzeigentext

Anzeigentexte der drei typischen Fehlschläge der festen Regeln aus #299, wie sie die Messung vom 31.12.2026 nannte (Regeln erkannten 17 von 192 Adressen, rund 20 weitere standen klar im Text). In allen steht die Bewerbungsadresse klar im Text, die Regeln ordnen sie aber nur als „unklar“ ein.

| Datei | Fehlschlag | Herkunft | Warum die Regeln sie nicht erkennen |
|---|---|---|---|
| `../bewerbungsadresse/freemail-3-unklar.json` | Adresse nach der Anschrift | echte BA-Anzeige, anonymisiert (#299, README dort) | „Dann bewirb Dich jetzt bei uns:“ steht über Anschrift und Telefon; zum Satz der Adresse gehört nur „E-Mail:“ in ihrer eigenen Zeile. |
| `schick-uns-eine-mail.md` | „Schick uns eine E-Mail an … mit deinem Lebenslauf“ | nachgebaut | Im selben Satz stehen „kein“ und „Online-Formular“: Verneinung und anderer Weg. |
| `rueckfragen-und-bewerbungen.md` | „Rückfragen und Bewerbungen an“ | nachgebaut | Zwischen der Zeile mit der Aufforderung und der Adresse stehen Name, Rolle und Telefon. |

**Nachgebaut:** Unter den 17 echten Anzeigen aus #299 kommen diese beiden Wortlaute nicht vor, und die Schnittstelle der BA war aus der Cloud-Sitzung nicht erreichbar. Die beiden Texte sind deshalb im Stil echter BA-Anzeigen nachgebaut, mit dem Wortlaut der Fehlschläge um die Adresse. Firmen, Personen, Anschriften, Telefonnummern und Domains sind erfunden (`example.org`, Erika Muster, 00000 Musterstadt). Ob sie gegen echte, anonymisierte Texte getauscht werden, entscheidet der PO (PR #335).

## Verwendung
`TextlesungFixturesTest` prüft je Text, dass die festen Regeln keine Bewerbungsadresse erkennen, und dass mit der Antwort einer KI (Attrappe) die Adresse als Bewerbungsadresse gilt, kenntlich als Wahl der KI und mit ihrer Zeile als Fundstelle. Die Prüfung mit dem echten Claude-Abo an diesen Texten steht im PR zu #326 bzw. in `PROGRESS.md`.
