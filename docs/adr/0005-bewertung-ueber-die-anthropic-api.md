# Bewertung über die Anthropic-API mit Claude Haiku 5.5

> Nachtrag vom 10.12.2026: Den globalen Key `ANTHROPIC_API_KEY`, das globale Tageslimit und die Aussage zum AVV löst [ADR 0006](0006-eigener-api-key-pro-jobsuchendem.md) ab: Jeder Jobsuchende hinterlegt seinen eigenen Key und hat sein eigenes Tageslimit. Anbieter, SDK, Modell und strukturierte Ausgabe gelten weiter wie unten beschrieben.

Die Bewertung der Treffer (§ 4.6) und das Vorausfüllen manueller Stellen (§ 4.3) laufen über die Anthropic-API. Standardmodell ist Claude Haiku 5.5 (`claude-haiku-5-5`), austauschbar über die Umgebungsvariable `LLM_MODELL` (z. B. `claude-sonnet-5-5`). Angebunden wird über das offizielle PHP-SDK `anthropic-ai/sdk` (neue Produktions-Abhängigkeit), hinter einem eigenen Interface, damit Tests ohne Netz laufen und der Anbieter austauschbar bleibt. Die Antwort kommt als strukturierte Ausgabe mit JSON-Schema, damit kein JSON aus Fließtext geraten werden muss. Der Key `ANTHROPIC_API_KEY` steht nur in `.env.local`.

Nachtrag vom 10.12.2026 (vom PO entschieden, PR #112): Als zweite neue Produktions-Abhängigkeit kommt `nyholm/psr7` dazu. Das SDK schickt seine Anfragen über einen PSR-18-Client und baut sie mit PSR-17-Fabriken. Den Client stellt der HTTP-Client von Symfony (`Psr18Client`), der dafür eine PSR-7-Implementierung braucht; `main` hatte keine, und ohne sie scheitert das SDK beim ersten Call. `nyholm/psr7` ist klein (keine weiteren Pakete) und wird von der Symfony-Doku für den `Psr18Client` genannt. Erwogen und verworfen: `guzzlehttp/psr7` (gleichwertig, bringt aber ein weiteres Paket mit) und eine eigene PSR-7-Implementierung bzw. der Verzicht auf das SDK (siehe „Eigener HTTP-Client statt SDK“).

Der Grund: Das Konzept verlangt nur ein „kleines Modell, per Konfiguration austauschbar“. Haiku 5.5 ist klein und günstig genug, um jeden Treffer automatisch zu bewerten, und lässt sich ohne Codeänderung gegen ein größeres Modell tauschen, wenn die Qualität nicht reicht. Das SDK und die strukturierte Ausgabe ersparen eigenen Code für HTTP, Wiederholungen und das Parsen der Antwort.

**Kosten** (Listenpreise Nov. 2026, grob 5.000 Token Eingabe und 600 Token Ausgabe pro Bewertung):

| Modell | pro Bewertung | 249 Treffer (Bestand vom 08.12.2026) |
|---|---|---|
| Haiku 5.5 | ≈ 0,08 Cent | ≈ 0,20 $ |
| Sonnet 5.5 | ≈ 1,6 Cent | ≈ 4 $ |

Gegen unbegrenzte Kosten gibt es zwei Sicherungen: ein Tageslimit `LLM_TAGESLIMIT` im Jobfinder (Standard 300 Calls pro Kalendertag, alle Zwecke zusammen) und ein Ausgabenlimit in der Anthropic-Console, das der PO setzt (#94). Jeder Call wird mit Tokens als `LlmVerbrauch` protokolliert und auf der Statusseite angezeigt.

**Datenschutz:** Bei jeder Bewertung gehen Lebenslauf und Prioritäten des Jobsuchenden an Anthropic, beim Vorausfüllen der eingefügte Anzeigentext. Für einen einzigen Nutzer, der das selbst entschieden hat, ist das vertretbar. Ab dem zweiten Nutzer braucht es einen AVV mit dem Anbieter (Konzept § 7).

## Considered Options

- **Sonnet 5.5 als Standard:** bessere Begründungen, aber rund zwanzigmal so teuer. Bleibt über `LLM_MODELL` erreichbar, falls Haiku im Alltag nicht reicht.
- **Ein anderer Anbieter (z. B. OpenAI, Mistral):** ähnliche Kosten und Fähigkeiten. Abgelehnt zugunsten eines einzigen Anbieters mit offiziellem PHP-SDK und strukturierter Ausgabe; das eigene Interface hält den Wechsel offen.
- **Lokales Modell auf dem VPS:** keine Daten bei Dritten und keine laufenden API-Kosten. Abgelehnt, weil der VPS (4 GB RAM, 2 vCores, keine GPU) dafür zu klein ist und kleine lokale Modelle deutlich schlechter bewerten.
- **Eigener HTTP-Client statt SDK:** keine neue Abhängigkeit. Abgelehnt, weil Wiederholungen, Fehlerarten und strukturierte Ausgabe dann selbst gebaut und gepflegt werden müssten.

## Consequences

- Ohne `ANTHROPIC_API_KEY` gibt es keine Bewertung; die Treffer bleiben „noch nicht bewertet“, die Statusseite sagt „LLM nicht eingerichtet“.
- Ist das Tageslimit erreicht, bleiben Treffer unbewertet und werden am nächsten Tag nachgeholt; nichts geht verloren, aber Bewertungen können sich verzögern.
- Ein Modellwechsel ändert die Scores. Weil jede Bewertung Modell und Prompt-Version speichert und nie überschrieben wird, bleibt nachvollziehbar, woher ein Score stammt.
- Persönliche Daten verlassen den Server. Wer später mehrere Nutzer zulässt, muss vorher den AVV abschließen oder ein Modell ohne Datenweitergabe wählen.
