# KI-Freigabe durch den Admin

Ein Admin kann einzelnen Jobsuchenden seinen eigenen Anthropic-API-Key freigeben (**KI-Freigabe**). Wer keinen gültigen eigenen Key hat, bekommt Bewertungen und „Vorausfüllen“ nach seiner Zustimmung über den Key dieses Admins, im Tageslimit, das der Admin festlegt. Das ändert [ADR 0006](0006-eigener-api-key-pro-jobsuchendem.md), K2: Einen globalen Key gibt es weiterhin nicht, aber ein Key wirkt nicht mehr nur für den, der ihn hinterlegt hat. Vom PO am 14.12.2026 per Entscheidungskarten entschieden (#196):

- **F1 Vorrang:** Ein gültiger eigener API-Key geht immer vor. Der Key des Admins springt nur ein, solange der Jobsuchende keinen gültigen eigenen hat, auch automatisch, wenn sein eigener ungültig wird oder sich nicht entschlüsseln lässt.
- **F2 Welcher Key:** der API-Key, den der freigebende Admin in seinem eigenen Konto hinterlegt hat. Kein zweiter Betreiber-Key, kein neues Secret. Jede Freigabe merkt sich, welcher Admin sie erteilt hat; dessen Key zahlt. Ein Admin ändert und beendet nur seine eigenen Freigaben; fremde sieht er in der Kontenliste mit dem freigebenden Admin. Für das eigene Konto gibt es keine Freigabe.
- **F3 Key des Admins fehlt oder ist ungültig:** Freigaben bleiben bestehen und ruhen nur (kein Call, kein Fehler, Hinweis „Bewertung aus: Key des Betreibers fehlt“); mit einem neuen gültigen Key laufen sie weiter. Meldet Anthropic 401/403 für den Key des Admins, gilt er als ungültig (K5), für ihn selbst und alle seine Freigaben. Aufgebrauchtes Guthaben pausiert den Key bis zum nächsten Tag, ebenfalls für ihn und alle seine Freigaben.
- **F4 Limit:** Der Admin setzt beim Freigeben ein Tageslimit je Jobsuchendem (vorbelegt mit `LLM_TAGESLIMIT`) und kann es später ändern. Der Jobsuchende kann es nur senken. Über die Freigabe zählen nur seine Calls über den Key eines Admins; sein eigenes Tageslimit (K3) gilt weiter für den eigenen Key.
- **F5 Zustimmung:** Eine Freigabe wirkt erst, wenn der Jobsuchende nach einem Hinweis zustimmt (Knopf „KI über den Betreiber nutzen“ in den Einstellungen und in der Trefferliste): Lebenslauf, Prioritäten und Stellen gehen über das Anthropic-Konto des Betreibers an Anthropic. Er kann die Freigabe jederzeit beenden, auch vor der Zustimmung (ohne Mail). Eine eigene Anfrage (#197) gilt als Zustimmung.
- **F6 Umfang:** Bewerten, Nachholen, „ältere Treffer bewerten“, „alle offenen neu bewerten“ und „Vorausfüllen“ (Text und URL) gehen über die Freigabe, alles im Tageslimit der Freigabe. Automatisch bewertet und nachgeholt werden nur Treffer, die nach der Zustimmung entstanden sind (wie K7); ältere sind die für „ältere Treffer bewerten“.
- **F7 Mails:** Freigabe erteilt → Mail an den Jobsuchenden mit Link zur Zustimmung, dazu der Hinweis in der App. Freigabe ausgeschaltet → kurze Mail (Bewertungen über den Betreiber enden, eigener Key möglich) und ein Hinweis in der App, bis der Jobsuchende ihn ausblendet. Ohne eingerichteten Mailversand wird trotzdem geschaltet, die Seite sagt, dass keine Mail rausging. Eine neue Anfrage (#197) schickt keine Mail, sie erscheint nur in der Kontenliste.
- **F8 Admin-Konto gelöscht:** In seiner Löschfrist ruhen seine Freigaben; mit der endgültigen Löschung enden sie, die Jobsuchenden bekommen die Mail wie beim Ausschalten und können neu anfragen. Die endgültige Löschung eines Jobsuchenden entfernt seine Freigabe; in seiner Löschfrist finden wie bisher keine Calls statt.
- **F9 Verbrauch:** `LlmVerbrauch` merkt sich, über welchen Key der Call lief (eigener oder Admin, mit dem Admin). Der Call zählt für den Jobsuchenden, für den er stattfand. Die Kontenliste zeigt je Konto die Calls über den Key eines Admins heute und in 30 Tagen, die Statusseite die Calls und Tokens über Admin-Keys als Summe.
- **F10 Sicherheit:** Messages tragen nur IDs. Der Key wird erst unmittelbar vor dem Call entschlüsselt und steht in keiner Seite, keinem Log und keiner Fehlermeldung, auch nicht der des Admins; eingereihte Messages enden nach dem Ausschalten ohne Call und ohne Fehler.

Der Grund: Für einen Teil der Beta-Nutzer ist ein eigenes Anthropic-Konto eine zu hohe Hürde. Der Betreiber will einzelnen von ihnen die Bewertung bezahlen, ohne die Kosten aller bei sich zu sammeln (der Grund für ADR 0006) und ohne ein zweites Secret zu pflegen. Die Zustimmung stellt sicher, dass niemand ungefragt seine Daten über ein fremdes Konto an Anthropic schickt.

## Considered Options

- **Zweiter Betreiber-Key als eigenes Secret:** unabhängig vom Konto eines Admins. Vom PO verworfen: ein Secret mehr, und die Kosten wären keinem Admin zugeordnet.
- **Globaler Key für alle (ADR 0005):** Abgelehnt aus denselben Gründen wie in ADR 0006.
- **Freigabe ohne Zustimmung des Jobsuchenden:** einfacher. Abgelehnt, weil dann Lebenslauf und Prioritäten ohne sein Wissen über ein fremdes Konto an Anthropic gingen.
- **Freigabe vor dem eigenen Key:** Abgelehnt; wer einen eigenen Key hinterlegt, will über sein eigenes Konto bewerten.

## Consequences

- Neue Tabelle `ki_freigabe` (je Jobsuchendem höchstens eine Zeile: Admin, Tageslimit, kleinerer Wert des Jobsuchenden, erteilt am, zugestimmt am, beendet am) und an `llm_verbrauch` die Herkunft des Keys samt Admin (Konzept § 5). Eine vom Admin beendete Freigabe bleibt als Zeile stehen, bis der Jobsuchende den Hinweis ausblendet.
- Die Datenschutzerklärung nennt die KI-Freigabe: Lebenslauf, Prioritäten und Stellen gehen dann über das Anthropic-Konto des Betreibers an Anthropic. Den Rechtstext prüft der PO (wie Q1).
- Der Admin trägt die Kosten der Calls über seinen Key; Grenze ist das Tageslimit je Freigabe, zweite Sicherung das Ausgabenlimit in seiner Anthropic-Console.
- Ein ungültiger oder pausierter Key des Admins legt alle seine Freigaben zugleich still; die Jobsuchenden sehen dann „Bewertung aus: Key des Betreibers fehlt“.
