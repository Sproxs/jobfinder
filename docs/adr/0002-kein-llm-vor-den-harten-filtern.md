# Kein LLM vor den harten Filtern

Die harten Kriterien der Suchprofile werden ausschließlich gegen Felder geprüft, die die Quelle strukturiert liefert, gegen Abfrageparameter (z. B. Vermittler- und Homeoffice-Filter der BA) und gegen einfache Textmuster bzw. Regex (z. B. für Vermittlerstellen oder eindeutige Gehaltsangaben). Ein LLM läuft erst danach, und zwar einmal pro Treffer in der Bewertung. Die dort aus dem Text gelesenen Angaben (Gehalt, Arbeitsmodell, Tech-Stack) werden angezeigt, aber nie zum Filtern verwendet. Damit fallen LLM-Kosten nur für die wenigen Stellen an, die durchkommen, statt für jede eingesammelte Stelle. Wir nehmen dafür eine unschärfere Filterung in Kauf.

## Considered Options

- **Jede Stelle vor dem Filtern anreichern**: Die Filter wären präzise (Gehalt und Arbeitsmodell auch aus dem Fließtext), aber für jede eingesammelte Stelle fiele ein LLM-Call an.
- **Vorfilter → Anreichern → Restfilter**: Ein Kompromiss, aber mit zwei Filterstufen und deutlich mehr Komplexität.

## Consequences

- Ein unbekannter Wert (kein Gehalt, kein Arbeitsmodell in der Quelle) schließt eine Stelle nie aus. Dadurch kommen mehr Treffer durch, die erst die Bewertung als unpassend erkennt.
- Die Erkennung von Vermittlerstellen über Textmuster übersieht einzelne Fälle oder schlägt fälschlich an.
- Wer später LLM-Angaben zum Filtern nutzen will, muss die Pipeline umbauen: Die Bewertung müsste dann vor der Sichtung laufen.

## Ausnahme: manuell erfasste Stellen

Fügt der Jobsuchende eine Stelle per URL oder Text ein, darf ein LLM Firma, Titel, Ort und Beschreibung vorausfüllen. Der Jobsuchende bestätigt die Felder, bevor die Stelle angelegt wird. Das widerspricht dieser Entscheidung nicht: Die Stelle einer manuellen Anzeige wird ohnehin direkt Treffer, das LLM-Ergebnis wird also nie zum Filtern genutzt.
