# Jobfinder

Werkzeug, das für einen Jobsuchenden laufend offene Stellen aus mehreren Quellen einsammelt, gegen seine Kriterien prüft und bewertet.

## Language

### Arbeitsmarkt

**Stelle**:
Eine tatsächlich offene Position bei einer Firma. Kann an mehreren Orten ausgeschrieben sein und mehrere Anzeigen haben. Stellen mit gleicher Firma und gleichem Titel gelten als dieselbe Stelle, bis der Jobsuchende sie ausdrücklich trennt.
_Avoid_: Job, Posting, Jobangebot

**Anzeige**:
Ein konkreter Eintrag zu einer Stelle in genau einer Quelle.
_Avoid_: Listing, Inserat, Ausschreibung

**Quelle**:
Ein Kanal, aus dem Anzeigen kommen: automatisch eingesammelt (z. B. Bundesagentur für Arbeit, Adzuna, ein Postfach mit Job-Alerts) oder vom Jobsuchenden selbst erfasst („manuell“, per Text oder URL). Eine manuelle Anzeige verschwindet nie von selbst.
_Avoid_: Provider, Portal, Feed

**Wiederveröffentlichung**:
Eine Stelle, die aus allen Quellen verschwunden war und innerhalb von 90 Tagen mit gleicher Firma und gleichem Titel wieder auftaucht, auch mit geändertem Text. Sie gilt als dieselbe Stelle.
_Avoid_: Repost, Duplikat

**Nicht mehr ausgeschrieben**:
Eine Stelle, zu der aktuell keine Quelle mehr eine Anzeige liefert. Beendet nicht den Bewerbungsstand.
_Avoid_: inaktiv, gelöscht, abgelaufen

**Vermittlerstelle**:
Eine Stelle, die eine Zeitarbeitsfirma oder ein Personalvermittler im Auftrag eines anderen Unternehmens ausschreibt.
_Avoid_: Zeitarbeit, Agenturstelle, ANÜ

**Arbeitsmodell**:
Wo gearbeitet wird: remote, hybrid, Homeoffice möglich, vor Ort oder unbekannt. „Homeoffice möglich“ heißt, dass die Quelle nicht zwischen remote und hybrid unterscheidet.
_Avoid_: Remote-Typ, Homeoffice, Arbeitsort-Art

**Gehalt**:
Jahresbrutto auf Vollzeit hochgerechnet, entweder von der Quelle eindeutig angegeben oder aus dem Anzeigentext gelesen. Gegen das Mindestgehalt eines Suchprofils zählt nur das von der Quelle angegebene. Ein geschätzter Wert, auch einer, den die Quelle selbst schätzt, ist kein Gehalt.
_Avoid_: Vergütung, Salary, Gehaltsschätzung

**Entfernung**:
Luftlinie vom Wohnort des Jobsuchenden zum nächstgelegenen Ort einer Stelle, der Koordinaten hat, in ganzen km. Auch der Umkreis eines Suchprofils wird vom Wohnort aus gemessen.
_Avoid_: Distanz, Pendelweg

### Jobsuchender

**Kandidatenprofil**:
Lebenslauf und Prioritäten des Jobsuchenden. Maßstab für jede Bewertung.
_Avoid_: Profil, CV, Nutzerprofil

**Suchprofil**:
Ein benanntes Bündel harter Kriterien, das festlegt, welche Stellen eingesammelt und durchgelassen werden. Hat keinen eigenen Ort, sondern einen Umkreis um den Wohnort; bei „nur remote“ gibt es keinen Umkreis. Ist ein Kriterium für eine Stelle unbekannt, schließt es sie nicht aus; einzige Ausnahme ist ein unbekanntes Arbeitsmodell außerhalb des Umkreises. Beeinflusst den Score nicht.
_Avoid_: Suche, Filter, Suchauftrag

**Keyword**:
Ein Begriff in einem Suchprofil, der eine Stelle trifft, wenn er irgendwo in Titel oder Text vorkommt, auch mitten im Wort (ohne Rücksicht auf Groß/Kleinschreibung). Ein Keyword aus mehreren Wörtern muss als Phrase vorkommen. Synonyme gibt es nicht.
_Avoid_: Suchbegriff, Tag, Stichwort

**Sichtung**:
Das Ergebnis der Prüfung einer Stelle gegen die Suchprofile eines Jobsuchenden, inklusive der Gründe, an welchen harten Kriterien sie gescheitert ist. Jede bekannte Stelle hat pro Jobsuchendem genau eine Sichtung. Entsteht oder ändert sich eine Stelle, wird sie gesichtet. Ändert sich ein Suchprofil oder der Wohnort, wird sie für alle noch ausgeschriebenen Stellen und für alle Treffer ab „Interessant“ neu berechnet.
_Avoid_: Prüfung, Match, Filterergebnis

**Treffer**:
Eine Sichtung, die alle harten Kriterien mindestens eines Suchprofils erfüllt, oder die der Jobsuchende ausdrücklich aufgenommen hat. Ein Treffer, der über „Neu“ hinaus ist, bleibt Treffer, auch wenn er die Kriterien später nicht mehr erfüllt.
_Avoid_: Match, Ergebnis, Vorschlag

**Bewertung**:
Die Einschätzung eines Treffers gegen das Kandidatenprofil: Score, Begründung und die dabei aus dem Anzeigentext gelesenen Angaben (z. B. Gehalt, Arbeitsmodell, Tech-Stack). Ein neuer Treffer wird automatisch einmal bewertet; danach entsteht eine neue Bewertung nur auf ausdrücklichen Wunsch, auch wenn sich das Kandidatenprofil ändert. Frühere Bewertungen bleiben erhalten.
_Avoid_: Anreicherung, Analyse, Scoring

**Score**:
Zahl von 0–100 in einer Bewertung, die angibt, wie gut eine Stelle zum Kandidatenprofil passt. Genau einer pro Treffer, unabhängig davon, über wie viele Suchprofile die Stelle gefunden wurde.
_Avoid_: Match-Score, Rating, Relevanz

**API-Key**:
Der eigene Schlüssel des Jobsuchenden für sein Anthropic-Konto, über das seine Treffer bewertet werden. Er wirkt nur für ihn, steht nur verschlüsselt im Jobfinder und wird nie wieder angezeigt, nur wann er hinterlegt wurde und seine letzten 4 Zeichen. Gespeichert wird er erst, wenn Anthropic ihn bei der Prüfung annimmt; weist Anthropic ihn später ab, gilt er als ungültig, bis der Jobsuchende einen neuen hinterlegt.
_Avoid_: Token, Schlüssel (für diesen Key), Zugangsdaten

**Tagesmail**:
Tägliche Zusammenfassung der Treffer, die seit der letzten Tagesmail neu zu Treffern geworden sind, unabhängig davon, wann die Anzeige veröffentlicht wurde. Jeder Treffer steht höchstens einmal in einer Tagesmail.
_Avoid_: Digest, Newsletter, Benachrichtigung

### Bewerbungsstand

Der Stand, den der Jobsuchende einem Treffer gibt: **Neu**, **Interessant**, **Beworben**, **Gespräch**, **Angebot**, **Verworfen** oder **Absage**. Der Jobsuchende kann frei zwischen allen Ständen wechseln. Jeder Wechsel wird festgehalten.

**Verworfen**:
Der Jobsuchende will die Stelle nicht (mehr), egal ob vor oder nach der Bewerbung. Kann einen Verwerfgrund haben.
_Avoid_: Abgelehnt, Zurückgezogen, Ignoriert

**Absage**:
Die Firma will den Jobsuchenden nicht.
_Avoid_: Abgelehnt, Rejection

**Funkstille**:
Eine Bewerbung, auf die die Firma seit längerer Zeit nicht reagiert hat. Ein Hinweis, kein eigener Bewerbungsstand.
_Avoid_: Ghosting, Keine Rückmeldung (als Status)
