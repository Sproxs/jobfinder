# Score bewertet gegen das Kandidatenprofil, nicht gegen Suchprofile

Eine Stelle kann über mehrere Suchprofile gefunden werden. Wir bewerten sie trotzdem genau einmal pro Jobsuchendem, und zwar gegen das Kandidatenprofil (Lebenslauf + Prioritäten). Suchprofile sind reine Netze: Sie bestimmen, was eingesammelt wird und die harten Kriterien besteht, beeinflussen den Score aber nicht. So hat jede Stelle einen eindeutigen Score in einer Liste, und Kosten entstehen nicht doppelt.

## Considered Options

- **Score pro Suchprofil**: Jedes Profil hätte eigene Gewichtungen haben können (z. B. ein Profil zum Ausprobieren anderer Jobtypen). Abgelehnt, weil das mehrere Scores pro Stelle, doppelte LLM-Kosten und eine uneindeutige Sortierung bedeutet hätte. Der Jobsuchende sucht *einen* Job, nicht einen pro Profil.

## Consequences

- Für Suchprofile, die bewusst vom Kandidatenprofil abweichen, ist der Score wenig aussagekräftig.
- Wer später Gewichtungen pro Profil einführen will, muss die Eindeutigkeit „ein Score pro Treffer“ aufgeben und das Datenmodell der Bewertung ändern.
