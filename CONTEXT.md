# Jobfinder

Werkzeug, das für einen Jobsuchenden laufend offene Stellen aus mehreren Quellen einsammelt, gegen seine Kriterien prüft und bewertet.

## Language

### Arbeitsmarkt

**Stelle**:
Eine tatsächlich offene Position bei einer Firma. Kann an mehreren Orten ausgeschrieben sein und mehrere Anzeigen haben. Stellen mit gleicher Firma und gleichem Titel gelten als dieselbe Stelle, bis ein Admin eine Anzeige ausdrücklich abtrennt; sie bekommt dann eine eigene Stelle, für alle. Ein Jobsuchender trennt nicht selbst, er macht nur einen Vorschlag zum Trennen. Eine Stelle gehört niemandem; ein Jobsuchender sieht sie aber nur über Anzeigen, die er sehen darf, und nur mit deren Angaben. Sind alle ihre aktiven Anzeigen private Anzeigen anderer (mindestens eine), ist sie für ihn nicht mehr ausgeschrieben wie jede andere und er bekommt für sie keine neue Sichtung. Seine bestehende Sichtung und sein Treffer bleiben; er sieht die Stelle dann weiter, aber nicht die privaten Anzeigen anderer.
_Avoid_: Job, Posting, Jobangebot

**Vorschlag zum Trennen**:
Der Hinweis eines Jobsuchenden an den Admin, dass eine Anzeige zu einer anderen Position gehört als ihre Stelle („ist eigene Stelle“). Bis der Admin trennt oder ablehnt, bleibt alles, wie es ist, auch für den Jobsuchenden selbst. Beim Trennen bleiben bestehende Treffer an der alten Stelle.
_Avoid_: Trennen für sich, Trennantrag, Meldung

**Anzeige**:
Ein konkreter Eintrag zu einer Stelle in genau einer Quelle. Anzeigen der öffentlichen Quellen (BA, Arbeitnow) sehen alle Jobsuchenden; eine private Anzeige sieht nur ihr Jobsuchender.
_Avoid_: Listing, Inserat, Ausschreibung

**Private Anzeige**:
Oberbegriff für eine Anzeige, die einem Jobsuchenden gehört und die nur er sieht: eine **manuelle Anzeige** (er hat sie hinzugefügt) oder eine **Anzeige aus einer Mail** (er hat die Mail bekommen). Ihre Angaben gelten nur für ihn, sie hängt wie jede Anzeige über Firma und Titel an einer Stelle, die auch andere sehen können, und sie wird mit seinem Konto gelöscht. Für andere zählt sie nicht: weder dafür, ob die Stelle ausgeschrieben ist, noch beim Sichten.
_Avoid_: private Stelle

**Manuelle Anzeige**:
Eine private Anzeige mit der Quelle „manuell“, die ein Jobsuchender selbst hinzugefügt hat (per Text oder URL); die andere Art privater Anzeigen ist die Anzeige aus einer Mail. Sie gehört dem Jobsuchenden, der sie hinzugefügt hat, und nur er sieht sie. Sie hängt wie jede Anzeige an einer Stelle, die auch andere sehen können, wenn die Stelle zusätzlich aktive Anzeigen hat, die nicht privat sind (also weder manuelle Anzeigen noch Anzeigen aus Mails). Ihre Angaben (Orte, Beschreibung, Gehalt usw.) gelten nur für ihn, nicht für andere. Sie verschwindet nie von selbst und wird mit dem Konto ihres Jobsuchenden gelöscht. Manuelle Anzeigen von vor der offenen Beta gehören dem ersten Admin-Konto. Nicht zu verwechseln mit einer „eigenen Stelle“: So heißt die Stelle, die beim Trennen für eine Anzeige entsteht; eine manuelle Anzeige hängt dagegen wie jede Anzeige an einer Stelle.
_Avoid_: private Stelle, manuelle Stelle

**Anzeige aus einer Mail**:
Eine private Anzeige aus einem Job-Alert oder einer Empfehlungsmail eines Portals (LinkedIn, StepStone, Indeed), die ein Jobsuchender an seine Alert-Adresse weitergeleitet hat. Sie gehört dem Empfänger der Mail, nur er sieht sie, und sie trägt nur Titel, Firma, Ort und den gekürzten Link. Ausnahme StepStone und Indeed: Deren Links lassen sich nicht kürzen; dort trägt sie den Originallink aus der Mail, nur verschlüsselt gespeichert und nur für den Empfänger sichtbar, dazu Ausschnitt und Gehalt, wenn die Mail sie nennt. Ein Einzelvorschlag von StepStone (eine Mail mit genau einer Stelle) nennt außerdem die Beschreibung der Stelle; die trägt sie dann ebenfalls, nur für den Empfänger, und die gilt wie eine Beschreibung aus einer anderen Quelle, nicht nur als Ausschnitt. Fügt der Empfänger am Treffer die ganze Anzeige ein (per Link oder als Text), trägt sie danach deren vollen Titel und Text, nur für ihn, mit Herkunft, Link und Datum; Firma und Kennung bleiben, eine spätere Mail ändert Titel und Text nicht, und der Text zählt wie eine Beschreibung aus einer anderen Quelle (#376). Nennt die Mail ein Arbeitsmodell, trägt sie auch das; es gilt nur für den Empfänger und ersetzt für ihn „unbekannt“ und „Homeoffice möglich“ aus anderen Quellen. Anders als eine manuelle Anzeige hat er sie nicht selbst erfasst, sie verschwindet 30 Tage nach der letzten Mail, die sie nennt (ruht sein Konto, erst nachdem es wieder aktiv ist), und solange sie aktiv ist, braucht ihre Stelle für ihn keinen Keyword-Treffer. Bekommen zwei Jobsuchende dieselbe Stelle per Mail, hat jeder seine eigene Anzeige. Ihre Quelle ist das Portal (etwa „linkedin“); im Datenmodell steht der Empfänger wie der Ersteller einer manuellen Anzeige unter „hinzugefügt von“ (`hinzugefuegt_von_id`).
_Avoid_: Mail-Stelle, Alert-Stelle, manuelle Anzeige (für Anzeigen aus Mails)

**Alert-Adresse**:
Die eigene Adresse eines Jobsuchenden im Jobfinder, an die er Job-Alerts und Empfehlungsmails der Portale weiterleitet. Sie hat einen zufälligen Teil, damit niemand sie errät, und steht in seinen Einstellungen. Er kann eine neue erzeugen; die alte gilt dann nicht mehr. Aus den Mails an sie entstehen seine Anzeigen aus Mails; Mails, aus denen keine Stelle erkannt wird, sind nicht erkannte Mails.
_Avoid_: Jobfinder-Adresse, Weiterleitungsadresse, Postfach (für die Adresse)

**Nicht erkannte Mail**:
Eine Mail an eine Alert-Adresse, aus der der Jobfinder keine Stelle erkannt hat, etwa weil es für den Absender keinen Parser gibt oder das Layout sich geändert hat. Dazu gehören auch **teilweise gelesene** Mails: Mails eines Portals, aus denen der Jobfinder nur einen Teil der Stellen lesen konnte; die gelesenen sind übernommen, der Hinweis nennt, wie viele fehlen („2 von 6 Stellen nicht gelesen“). Sie gehört dem Jobsuchenden dieser Alert-Adresse, nur er sieht sie, in seinen Einstellungen, eine teilweise gelesene zusätzlich als Zeile in seiner Trefferliste. Sie wird nach 30 Tagen gelöscht, mit seinem Konto ebenso. Im Datenmodell heißt sie `UnverarbeiteteMail`.
_Avoid_: nicht auslesbare Mail, unverarbeitete Mail (im Text), fehlerhafte Mail

**Quelle**:
Ein Kanal, aus dem Anzeigen kommen: automatisch eingesammelt, entweder öffentlich für alle (Bundesagentur für Arbeit, Arbeitnow) oder aus den Mails, die ein Jobsuchender an seine Alert-Adresse weiterleitet (siehe Anzeige aus einer Mail), oder vom Jobsuchenden selbst erfasst („manuell“, per Text oder URL, siehe Manuelle Anzeige).
_Avoid_: Provider, Portal, Feed

**Wiederveröffentlichung**:
Eine Stelle, die aus allen Quellen verschwunden war und innerhalb von 90 Tagen mit gleicher Firma und gleichem Titel wieder auftaucht, auch mit geändertem Text. Sie gilt als dieselbe Stelle.
_Avoid_: Repost, Duplikat

**Nicht mehr ausgeschrieben**:
Eine Stelle, zu der aktuell keine Quelle mehr eine Anzeige liefert, die der Jobsuchende sehen darf. Gilt deshalb je Jobsuchendem: Eine private Anzeige hält die Stelle nur für ihren Jobsuchenden ausgeschrieben; für andere zählen nur Anzeigen, die nicht privat sind. Beendet nicht den Bewerbungsstand.
_Avoid_: inaktiv, gelöscht, abgelaufen

**Vermittlerstelle**:
Eine Stelle, die eine Zeitarbeitsfirma oder ein Personalvermittler im Auftrag eines anderen Unternehmens ausschreibt.
_Avoid_: Zeitarbeit, Agenturstelle, ANÜ

**Arbeitsmodell**:
Wo gearbeitet wird: remote, hybrid, Homeoffice möglich, vor Ort oder unbekannt. „Homeoffice möglich“ heißt, dass die Quelle nicht zwischen remote und hybrid unterscheidet. Gilt für alle gleich, außer bei einer Anzeige aus einer Mail: Deren Arbeitsmodell gilt nur für ihren Empfänger.
_Avoid_: Remote-Typ, Homeoffice, Arbeitsort-Art

**Gehalt**:
Jahresbrutto auf Vollzeit hochgerechnet, entweder von der Quelle eindeutig angegeben oder aus dem Anzeigentext gelesen. Gegen das Mindestgehalt eines Suchprofils zählt nur das von der Quelle angegebene. Ein geschätzter Wert, auch einer, den die Quelle selbst schätzt, ist kein Gehalt.
_Avoid_: Vergütung, Salary, Gehaltsschätzung

**Entfernung**:
Luftlinie vom Wohnort des Jobsuchenden zum nächstgelegenen Ort einer Stelle, der Koordinaten hat, in ganzen km. Auch der Umkreis eines Suchprofils wird vom Wohnort aus gemessen.
_Avoid_: Distanz, Pendelweg

### Jobsuchender

**Bestätigtes Konto**:
Das Konto eines Jobsuchenden, dessen E-Mail-Adresse er über den Link aus der Bestätigungsmail bestätigt hat. Erst ein bestätigtes Konto kann sich anmelden. Konten von vor der offenen Beta und das erste Konto einer frischen Instanz gelten als bestätigt. Ein Konto, das nie bestätigt wird, wird gelöscht, sobald 7 Tage seit der Registrierung um sind und kein Bestätigungslink mehr gültig ist. Ob für ein bestätigtes Konto gesucht, gesichtet und bewertet wird, hängt davon ab, ob es ein **Zugelassenes Konto** ist.
_Avoid_: aktiviertes Konto, verifiziertes Konto, freigeschaltetes Konto

**Zugelassenes Konto**:
Ein bestätigtes Konto, das ein Admin auf der Seite „Konten“ zugelassen hat (**Zulassung**, [ADR 0009](docs/adr/0009-zulassung-neuer-konten.md)). Ist der Admin-Schalter „Neue Konten müssen zugelassen werden“ an (Standard), ist ein Konto nach dem Bestätigen der E-Mail ein **wartendes Konto**: Es kann sich anmelden, Kandidatenprofil und Suchprofile einrichten, seinen API-Key hinterlegen, sein Passwort ändern und sein Konto löschen, ruht aber wie in der Löschfrist: keine Abfragen, kein Sichten, keine LLM-Calls außer der Prüfung des eigenen API-Keys, kein „Stelle hinzufügen“. Ein Admin lässt es zu oder lehnt es ab; abgelehnt oder 30 Tage nach der Bestätigung noch wartend, wird es sofort endgültig gelöscht, ohne Löschfrist. Ist der Schalter aus, ist ein Konto mit der Bestätigung zugelassen. Bestätigte Konten von vor der Zulassung, jeder Admin und das erste Konto einer frischen Instanz gelten als zugelassen.
_Avoid_: freigegebenes Konto (Freigabe heißt die KI-Freigabe), freigeschaltetes Konto, aktiviertes Konto

**Löschfrist**:
Die 7 Tage zwischen dem Antrag eines Jobsuchenden, sein Konto zu löschen, und der endgültigen Löschung. Mit dem Antrag werden alle Sitzungen des Kontos ungültig. In der Löschfrist ruht das Konto: keine Anmeldung, keine Abfragen, kein Sichten, keine LLM-Calls. Bis zu ihrem Ende bricht der Link aus der Mail die Löschung ab, danach sind seine Daten weg, außer in Backups bis zu deren Rotation. Stellen bleiben.
_Avoid_: Karenzzeit, Papierkorb, deaktiviertes Konto

**Kandidatenprofil**:
Lebenslauf und Prioritäten des Jobsuchenden. Maßstab für jede Bewertung. Dazu optional ein Musteranschreiben als Stilvorlage für Anschreiben; es zählt nicht zum Maßstab der Bewertung.
_Avoid_: Profil, CV, Nutzerprofil

**Suchprofil**:
Ein benanntes Bündel harter Kriterien, das festlegt, welche Stellen eingesammelt und durchgelassen werden. Hat keinen eigenen Ort, sondern einen Umkreis um den Wohnort; bei „nur remote“ gibt es keinen Umkreis. Ist ein Kriterium für eine Stelle unbekannt, schließt es sie nicht aus; einzige Ausnahme ist ein unbekanntes Arbeitsmodell außerhalb des Umkreises. Beeinflusst den Score nicht. Legt außerdem fest, ob seine Treffer in die Tagesmail kommen (#268).
_Avoid_: Suche, Filter, Suchauftrag

**Keyword**:
Ein Begriff in einem Suchprofil, der eine Stelle trifft, wenn er irgendwo in Titel oder Text vorkommt, auch mitten im Wort (ohne Rücksicht auf Groß/Kleinschreibung). Ein Keyword aus mehreren Wörtern muss als Phrase vorkommen. Synonyme gibt es nicht.
_Avoid_: Suchbegriff, Tag, Stichwort

**Sichtung**:
Das Ergebnis der Prüfung einer Stelle gegen die Suchprofile eines Jobsuchenden, inklusive der Gründe, an welchen harten Kriterien sie gescheitert ist. Pro Jobsuchendem und Stelle gibt es höchstens eine Sichtung; eine neue Sichtung bekommen nur Stellen, die er sehen darf, also nicht solche, deren aktive Anzeigen alle private Anzeigen anderer sind (mindestens eine). Eine solche Stelle ist für ihn nicht mehr ausgeschrieben wie eine Stelle ganz ohne aktive Anzeige; für beide bleiben bestehende Sichtungen und Treffer bei „Neu“, Treffer ab „Gemerkt“ werden beim neuen Sichten neu berechnet. Entsteht oder ändert sich eine Stelle, wird sie gesichtet. Ändert sich ein Suchprofil oder der Wohnort, wird sie für alle Stellen, die für ihn noch ausgeschrieben sind, und für alle Treffer ab „Gemerkt“ neu berechnet.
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

**Datengrundlage**:
Angabe in einer Bewertung, wie viel über die Stelle bekannt war: **gut** (die Beschreibung ist vollständig und aussagekräftig), **mittel** (vollständig, lässt aber Wesentliches offen) oder **dünn** (nur ein Ausschnitt der Anzeige lag vor oder die Beschreibung fehlte). Sie sagt nichts darüber, wie gut die Stelle passt, und verändert den Score nicht. Bei „dünn“ lohnt es sich, die Anzeige selbst zu lesen; kennt der Jobfinder nur kurze Angaben aus einer Mail, kann der Jobsuchende am Treffer die ganze Anzeige einfügen (siehe Anzeige aus einer Mail).
_Avoid_: Konfidenz (früherer Name, nicht mehr verwendet), Sicherheit, Zuverlässigkeit

**API-Key**:
Der eigene Schlüssel des Jobsuchenden für sein Anthropic-Konto, über das seine Treffer bewertet werden. Er wirkt für ihn und, wenn er Admin ist, für die Jobsuchenden, denen er eine KI-Freigabe erteilt hat; ein gültiger eigener Key geht der KI-Freigabe immer vor. Er steht nur verschlüsselt im Jobfinder und wird nie wieder angezeigt, nur wann er hinterlegt wurde und seine letzten 4 Zeichen. Gespeichert wird er erst, wenn Anthropic ihn bei der Prüfung annimmt; weist Anthropic ihn später ab, gilt er als ungültig, bis der Jobsuchende einen neuen hinterlegt.
_Avoid_: Token, Schlüssel (für diesen Key), Zugangsdaten

**Claude-Abo**:
Das eigene Claude-Abo des Jobsuchenden (ab Pro) als zweiter Weg für Anschreiben neben dem API-Key. Die Einstellung **„Anschreiben schreiben über“** hat drei Werte: API-Key (Standard, wie bisher), Claude-Abo und Claude-Abo mit API-Key als Ersatz nach 4 Stunden ohne Antwort; sie gilt für Entwerfen, Überarbeiten, das Schreiben und Prüfen automatischer Bewerbungen und die Suche nach der Bewerbungsadresse durch die KI (im Anzeigentext, samt der Ansprechpartner darin, und in der Originalanzeige) und nur für Konten, die für das automatische Bewerben freigegeben sind. Über das Abo macht der Jobfinder keinen Call: Der KI-Schritt wartet, bis eine geplante Aufgabe im Claude-Konto des Jobsuchenden ihn über die Abo-Schnittstelle als **Abo-Auftrag** abholt und das Ergebnis zurückgibt, also bis zu eine Stunde später; mit hinterlegtem **Start-Token** startet der Jobfinder die Aufgabe selbst, sobald etwas wartet. Das Ergebnis durchläuft dieselben Prüfungen wie über den API-Key; Tageslimit und Verbrauch zählen es nicht. Der Ersatz nach 4 Stunden läuft nur über den eigenen gültigen API-Key, nie über eine KI-Freigabe; ohne ihn wartet der Schritt weiter auf das Abo. Zugangsdaten zum Claude-Konto speichert der Jobfinder nie.
_Avoid_: Claude-Konto (für den Weg), Abo-Modus, Pro-Weg

**Abo-Schlüssel**:
Der Schlüssel, mit dem sich die geplante Aufgabe im Claude-Abo beim Jobfinder anmeldet. Er erlaubt nur, offene Abo-Aufträge des eigenen Kontos abzuholen und Ergebnisse zurückzugeben, nie den Versand oder anderes. Der Jobfinder zeigt ihn einmal beim Erzeugen und speichert nur seinen Hash; je Konto gilt höchstens einer, ein neuer widerruft den alten, und der Jobsuchende kann ihn jederzeit widerrufen. Ein widerrufener Schlüssel wird gelöscht. Nicht zu verwechseln mit dem API-Key.
_Avoid_: Token, API-Key (für diesen Schlüssel), Zugangsdaten

**Start-Token**:
Das Token des API-Triggers der geplanten Aufgabe im Claude-Abo, das Anthropic einmal anzeigt. Zusammen mit der **Start-Adresse** (`https://api.anthropic.com/v1/claude_code/routines/…/fire`) hinterlegt der Jobsuchende es freiwillig in den Einstellungen; dann startet der Jobfinder die Aufgabe selbst, sobald ein KI-Schritt auf das Abo wartet, höchstens alle 5 Minuten, statt auf ihren nächsten stündlichen Lauf zu warten. Es kann nur diese eine Aufgabe starten und nichts lesen, steht nur verschlüsselt in der Datenbank und wird nie wieder angezeigt. Lehnt Anthropic es ab (401, 403, 404), ist das Starten abgeschaltet, bis ein neues hinterlegt wird. Nicht zu verwechseln mit dem Abo-Schlüssel (mit dem die Aufgabe zum Jobfinder kommt) und dem API-Key.
_Avoid_: Abo-Schlüssel, API-Key (für dieses Token), Trigger-Key

**KI-Freigabe**:
Ein Admin gibt einem Jobsuchenden seinen eigenen API-Key frei, für jede Funktion einzeln (Bewerten, Vorausfüllen, Anschreiben), mit einem gemeinsamen Tageslimit für Bewerten und Vorausfüllen und einem eigenen für Anschreiben (vorbelegt mit 5, #288); beide kann der Jobsuchende nur senken. Anschreiben umfasst Entwerfen und Überarbeiten und nutzt das größere, teurere Modell. Jede Funktion wirkt erst nach der Zustimmung des Jobsuchenden zu genau dieser Funktion und nur, solange er keinen gültigen eigenen API-Key hat: Dann laufen seine Bewertungen, das Vorausfüllen bzw. seine Anschreiben über das Anthropic-Konto dieses Admins. Eine später dazugeschaltete Funktion braucht eine neue Zustimmung. Fehlt der Key des Admins oder ist er ungültig, ruht sie für alle Funktionen. Der Admin oder der Jobsuchende kann sie jederzeit beenden, der Jobsuchende auch jede Funktion einzeln; mit der endgültigen Löschung des Admins endet sie. Ein Jobsuchender ohne gültigen eigenen API-Key kann sie anfragen; die Anfrage gilt als Zustimmung zu allen Funktionen, die ein Admin daraufhin freigibt und die ihr Hinweis nannte (eine Anfrage von vor #288 nennt Anschreiben nicht), oder er lehnt sie ab.
_Avoid_: Freischaltung, freigeschaltetes Konto (ist _Avoid_ für Bestätigtes Konto), Betreiber-Key, Sponsoring

**Tagesmail**:
Zusammenfassung der neuen Treffer an den Wochentagen, die der Jobsuchende gewählt hat, nachdem er sie selbst eingeschaltet hat; dazu seine Termine, der Beginn einer Funkstille und ein Hinweis, wenn die KI-Bewertung ausfällt. Neu heißt: seit dem Einschalten zum Treffer geworden und noch nicht für die Tagesmail geprüft, unabhängig davon, wann die Anzeige veröffentlicht wurde. Jeder Treffer wird genau einmal für die Tagesmail geprüft (nach seiner Bewertung, ohne KI nach seinem Entstehen) und steht deshalb höchstens einmal darin (vom PO am 25.12.2026 entschieden, Konzept § 4.8). Umgesetzt sind Einschalten in den Einstellungen und der Versand mit den Treffern (#260) zur gewählten Stunde an den gewählten Wochentagen ab dem gewählten Mindest-Score (#261), dazu das Abbestellen ohne Anmeldung über den Link am Ende jeder Tagesmail (#262), oben die Termine von heute bis zum Tag der nächsten Mail (#263), der Hinweis auf eine Funkstille, einmal, wenn sie beginnt (#264), und der Hinweis, wenn Treffer länger als 24 Stunden auf ihre KI-Bewertung warten, einmal je Ausfall mit dem Grund (#265). Nach 60 Kalendertagen ohne angemeldete Nutzung (ab „zuletzt aktiv“ oder dem Einschalten, je nachdem, was später war) kommt eine letzte Tagesmail, die das sagt, danach ist sie aus; am Konto ändert sich sonst nichts (#266). Eine **Probemail** schickt der Jobsuchende selbst per Knopf in den Einstellungen: die Tagesmail mit den Treffern der letzten 24 Stunden an die Adresse seines Kontos, höchstens 3 pro Stunde, auch bei ausgeschalteter Tagesmail; dadurch gilt nichts als geprüft oder gemeldet (#267). Treffer kommen nur hinein, wenn sie mindestens ein aktives Suchprofil mit Häkchen „Treffer in die Tagesmail“ erfüllen (Standard an); Termine und Funkstille hängen nicht davon ab; der Hinweis auf eine ausgefallene KI-Bewertung zählt nur Treffer, die in die Mail kämen, also nur solche mit einem Suchprofil mit Häkchen (#268). Bei Konten, die für das automatische Bewerben freigegeben sind, steht ganz oben, welche automatischen Bewerbungen seit der letzten Tagesmail verschickt wurden (auch im Probelauf, so gekennzeichnet) und welche seitdem zu wartenden Bewerbungen wurden, mit Grund, je einmal, und ob der Versand pausiert; das löst auch allein eine Mail aus (#305).
_Avoid_: Digest, Newsletter, Benachrichtigung

### Bewerbungsstand

Der Stand, den der Jobsuchende einem Treffer gibt: **Neu**, **Gemerkt**, **Beworben**, **Gespräch**, **Angebot**, **Verworfen** oder **Absage**. Der Jobsuchende kann frei zwischen allen Ständen wechseln. Jeder Wechsel wird festgehalten. Eine automatisch verschickte Bewerbung setzt den Stand auf „Beworben“.

**Gemerkt**:
Der Jobsuchende will sich die Stelle merken (Knopf „Merken“). Bis #344 hieß der Stand „Interessant“; gespeichert ist weiter der Wert `interessant`. „Merken“ startet selbst keine Bewerbung. Bei eingeschaltetem Versand bewirbt sich der Jobfinder ab der Schwelle aber auch auf gemerkte Treffer, genau wie auf neue (Konzept § 4.12). Eine Bewerbung startet der Jobsuchende mit „Bewerben“.
_Avoid_: Interessant (alter Name), Favorit, Merkliste, Vorgemerkt

**Bewerben** (Knopf):
Der Jobsuchende will sich bewerben, bei einem Treffer im Stand „Neu“ oder „Gemerkt“, dessen Stelle noch ausgeschrieben ist. Der Wunsch steht am Treffer; der Stand bleibt. Bei eingeschaltetem Versand schreibt die KI, die zweite KI prüft, und die Bewerbung geht von selbst raus, ohne Mindest-Score, ohne Abstand und vor den übrigen. Ist der Versand aus, geht nichts von selbst raus (Konzept § 4.12).
_Avoid_: Interessant, bitte bewerben

**Stoppen** (Knopf):
Hält eine automatische Bewerbung an, solange sie nicht verschickt ist, auch eine, die die Automatik gestartet hat. Sie geht dann nicht raus, und die Automatik fasst den Treffer nicht mehr an, bis der Jobsuchende „Bewerben“ tippt. „Verwerfen“ stoppt genauso. Der Stand bleibt (Konzept § 4.12).
_Avoid_: Abbrechen, Pausieren

**Verworfen**:
Der Jobsuchende will die Stelle nicht (mehr), egal ob vor oder nach der Bewerbung. Kann einen Verwerfgrund haben. „Verwerfen“ an einer automatischen oder wartenden Bewerbung meint genau diesen Stand; damit geht keine Bewerbung mehr raus.
_Avoid_: Abgelehnt, Zurückgezogen, Ignoriert

**Absage**:
Die Firma will den Jobsuchenden nicht.
_Avoid_: Abgelehnt, Rejection

**Funkstille**:
Hinweis an einem Treffer im Stand Beworben, wenn seit dem Wechsel auf „Beworben“ eine einstellbare Zahl von Tagen (Standard 14) vergangen ist, ohne Wechsel des Bewerbungsstands und ohne Termin. Ein Termin mit Datum ab heute unterdrückt den Hinweis; nach einem vergangenen Termin läuft die Frist ab dessen Datum neu (Konzept § 4.11). Kein eigener Bewerbungsstand. Er steht in der Übersicht der laufenden Bewerbungen und in der Detailansicht; „Nachfassen“ legt einen Termin an. Die Tagesmail meldet ihn einmal, wenn er beginnt, mit Link zur Detailansicht (#264); endet die Funkstille und beginnt neu, wieder.
_Avoid_: Ghosting, Keine Rückmeldung (als Status)

### Bewerben

Der Jobfinder verwaltet Bewerbungen und bereitet die Unterlagen vor; abschicken macht der Jobsuchende selbst. Mit M8 ([ADR 0011](docs/adr/0011-automatisch-bewerben-per-mail.md); der Versand ist mit #303 umgesetzt, der automatische Ablauf mit #304) verschickt der Jobfinder sie auch automatisch per Mail aus dem eigenen Postfach des Jobsuchenden, wenn der es eingeschaltet hat und der Treffer eine Bewerbungsadresse hat (erkannt oder vom Jobsuchenden selbst eingetragen); sonst schickt der Jobsuchende weiter selbst ab. Fremde Formulare füllt der Jobfinder nicht aus. Ein eigenes Objekt „Bewerbung“ gibt es nicht: „Bewerbung“ ist nur ein Wort der Oberfläche für einen Treffer ab „Beworben“, und alles Folgende hängt am Treffer.

**Laufende Bewerbung**:
Ein Treffer im Bewerbungsstand Beworben, Gespräch oder Angebot.
_Avoid_: aktive Bewerbung, offene Bewerbung, Bewerbungsvorgang

**Dokument**:
Eine Datei (PDF, JPG oder PNG), die der Jobsuchende im Jobfinder ablegt, um sie in Bewerbungsmappen zu verwenden: allgemein für sein Konto (z. B. Lebenslauf, Zeugnisse) oder an einem Treffer (z. B. das fertige Anschreiben dieser Bewerbung). Hat eine Art (Anschreiben, Lebenslauf, Zeugnis, Sonstiges). Ein allgemeines Dokument kann als Standard markiert sein, dann ist es in jeder Mappe vorausgewählt; ein Dokument an einem Treffer nicht, es steht nur in der Mappe dieses Treffers zur Auswahl und ist dort immer vorausgewählt. Steht samt Name und Dateiname nur verschlüsselt im Jobfinder. Ein Dokument der Art Lebenslauf ist nicht der Lebenslauf im Kandidatenprofil.
_Avoid_: Anhang, Datei (als Fachbegriff), Unterlage, Upload

**Bewerbungsmappe**:
Die Dokumente, die der Jobsuchende für einen Treffer auswählt (zur Auswahl: die allgemeinen Dokumente und die dieses Treffers; vorausgewählt: alle Dokumente dieses Treffers und die als Standard markierten allgemeinen), in der Reihenfolge Anschreiben, Lebenslauf, Zeugnisse, Sonstiges, heruntergeladen als eine PDF oder als ZIP. Jeder Download wird mit den enthaltenen Dokumenten festgehalten. Kurz: Mappe.
_Avoid_: Bewerbungsunterlagen (als Fachbegriff), Paket, Portfolio

**Anschreiben**:
Der Text, mit dem sich der Jobsuchende auf einen Treffer bewirbt; höchstens eines je Treffer. Ein KI-Entwurf aus Kandidatenprofil, Stelle, den **Ansprechpartnern** des Treffers (falls vorhanden) und optionalem **Musteranschreiben** (Stilvorlage im Kandidatenprofil), den der Jobsuchende frei bearbeitet, neu entwerfen oder per Anweisung überarbeiten lässt und herauskopiert. Nach einer Überarbeitung bleibt die vorige Fassung erhalten und lässt sich mit „Rückgängig“ wiederherstellen, bis ein neuer Entwurf kommt oder der Jobsuchende den Text leert und speichert. Das fertig gesetzte Anschreiben als PDF ist ein Dokument der Art Anschreiben.
_Avoid_: Motivationsschreiben, Cover Letter, Begleitschreiben

**Termin**:
Ein Datum an einem Treffer: Gespräch, Frist, Nachfassen oder Sonstiges, mit oder ohne Uhrzeit (mit Uhrzeit optional mit Dauer), optional mit Ort oder Link und Notiz, als Kalenderdatei (.ics) herunterladbar.
_Avoid_: Ereignis, Erinnerung, Event

**Ansprechpartner**:
Eine Person auf Seiten der Firma zu einem Treffer, mit Name, Rolle, E-Mail und Telefon. Der Jobsuchende trägt sie ein, oder die KI liest sie aus dem Anzeigentext (nur bei Konten, die für das automatische Bewerben freigegeben sind, und nur, wenn der Treffer noch keinen hat; gekennzeichnet mit „aus der Anzeige“); danach gilt für beide dasselbe. Daten Dritter: nur verschlüsselt im Jobfinder; an das LLM gehen sie nur beim Entwurf eines Anschreibens zu ihrem Treffer und, mit Name und Rolle, beim Schreiben einer **automatischen Bewerbung** zu ihrem Treffer.
_Avoid_: Kontakt, Recruiter (als Fachbegriff), Kontaktperson

**Bewerbungsadresse**:
Die Mailadresse, an die man sich auf eine Stelle bewerben kann. Erkannt wird sie nur, wenn sie wörtlich in der Anzeige, in der verlinkten Originalanzeige der Firma oder auf der Webseite der Firma steht; auf den Seiten der Firma zählen auch das Ziel eines `mailto:`-Links und eine Adresse hinter einem Spamschutz, nie ein versteckter Teil der Seite. Gesucht wird in dieser Reihenfolge: feste Regeln im Anzeigentext; finden sie keine, liest eine KI den ganzen Anzeigentext; findet auch sie keine, wählt eine KI unter den Adressen der Originalanzeige; findet sie auch dort keine, wählt eine KI unter den Adressen auf der Webseite der Firma; der erste klare Fund gilt. Von der Webseite der Firma gilt eine Adresse nur, wenn eine abgerufene Seite derselben Domain den Firmennamen nennt, auch im Fuß oder im Seitentitel; endet der Firmenname der Anzeige auf den Ort der Stelle, genügt der Name ohne Ort, aber nur mit Rechtsform („Muster GmbH“ für „Muster GmbH München“, nicht „Muster“); Jobportale und Firmenverzeichnisse zählen nie, und info@ oder kontakt@ nur, wenn die Seite ausdrücklich zur Bewerbung an sie auffordert. Bewerbungs- und Personaladressen (bewerbung@, jobs@, karriere@, Personalabteilung) können Bewerbungsadressen sein, auf den Seiten der Firma (Originalanzeige und Webseite) auch dann, wenn die Seite sie nur für Fragen zur Bewerbung oder Stelle nennt und die Firma ein Formular anbietet, nie bei ausgeschlossener Mail; Adressen nur für fachliche Fragen, für Datenschutz, Barrierefreiheit oder Schwerbehinderung und info@ aus dem Impressum sind es nicht, und eine unklare Adresse zählt nicht. Im Anzeigentext kann auch die Adresse einer Person aus dem Recruiting, die nur als Kontakt genannt ist, Bewerbungsadresse sein, auch bei „Rückfragen und Bewerbungen an“; was die KI dort nennt, verwirft der Jobfinder nur, wenn es nicht vollständig im Text steht oder eine Datenschutz-Adresse oder eine zum Teilen der Stelle ist. In der Originalanzeige wählt die KI nur unter den dort gefundenen Adressen; der Jobfinder verwirft eine Adresse, die nicht darunter steht oder die die festen Regeln einem anderen Zweck zuordnen (etwa Rückfragen an eine Person, Datenschutz, Teilen der Stelle), auch wenn sie einer Person aus dem Recruiting gehört. Auf den Seiten der Firma sieht die KI je Adresse ihre Zeile, die Überschrift des Abschnitts und ein kurzes Stück Text davor und danach, nicht die ganze Seite. Schließt die Anzeige eine Bewerbung per Mail aus („nur über unser Portal“, „nicht per E-Mail“), gibt es keine Bewerbungsadresse. Eine Freemail-Adresse (etwa gmail.com, gmx.de, web.de) kann eine Bewerbungsadresse sein und wird gekennzeichnet. Der Jobsuchende kann sie an seinem Treffer ändern, selbst eintragen oder entfernen; seine Angabe geht vor, und der Jobfinder verschickt die automatische Bewerbung an sie wie an eine erkannte. Den Knopf „Abschicken“ an einer wartenden Bewerbung gibt es nur bei der erkannten Adresse. Verlangt die Anzeige ein Portal oder Formular, wird keine Bewerbungsadresse erkannt, höchstens ein Bewerbungslink. Nennen die Webseite der Firma oder die Originalanzeige nur eine allgemeine Adresse (info@, kontakt@, hello@ …), wird sie nicht erkannt, aber an der wartenden Bewerbung und in der Detailansicht zum Übernehmen angeboten; erst „Übernehmen“ macht sie zur eigenen Angabe. Führt der Link der Anzeige zu einem Jobportal, zählen Adressen des Portals nie, Adressen der Firma auf dessen Seite schon. Eine erfolglose Suche ist nicht endgültig: Nach einem kurzen Ausfall einer Seite ruft der Jobfinder sie noch bis zu zweimal ab, und mit „Erneut suchen“ startet der Jobsuchende Originalanzeige und Webseite der Firma neu, je Anzeige einmal am Tag; bis das neue Ergebnis da ist, bleibt das bisherige.
_Avoid_: Kontaktadresse, Empfänger (als Fachbegriff), Bewerbungs-E-Mail

**Bewerbungslink**:
Der Link zu einem Portal oder Formular, über das man sich auf eine Stelle bewirbt, wenn die Anzeige keine Bewerbungsadresse nennt; gefunden in der Anzeige oder der verlinkten Originalanzeige, gibt es dort keinen, seit #365 auch auf der Webseite der Firma (eine abgerufene Seite mit einem Formular zum Bewerben, nur von einer Webseite, deren Seiten den Firmennamen nennen). Der Jobfinder füllt dort nichts aus, er bietet den Link an der wartenden Bewerbung zum Öffnen an, und der Jobsuchende bewirbt sich selbst. Nicht zu verwechseln mit dem Link der Anzeige selbst (etwa der externen URL der BA), der zur Originalanzeige führt.
_Avoid_: Bewerbungs-URL, Formularlink, Portal-Link

**Automatische Bewerbung**:
Eine Bewerbung, die der Jobfinder ohne Freigabe im Einzelfall schreibt, von einer zweiten KI prüfen lässt und per Mail aus dem eigenen Postfach des Jobsuchenden an die Bewerbungsadresse schickt, mit Lebenslauf und Zeugnissen im Anhang. In Frage kommen Treffer bei „Neu“ und „Gemerkt“ mit Score ab einer Schwelle (Standard 75), ältere von vor dem Einschalten erst mit Bewerbungsadresse, und alle Treffer, bei denen der Jobsuchende „Bewerben“ getippt hat, ohne Mindest-Score; nie gestoppte (Stoppen); höchstens eine bestimmte Zahl am Tag (Standard 5), nur von 7 bis 22 Uhr, einzeln mit ein paar Minuten Abstand (#333) und an dieselbe Firma höchstens eine in 90 Tagen. Danach steht der Treffer auf „Beworben“. Kein eigenes Objekt: Sie hängt am Treffer wie das Anschreiben, das ihr Mailtext ist. Nur für Konten, die ein Admin in der Kontenliste dafür freigegeben hat; erst nur das des PO. An derselben Firma geht ein Treffer mit „Bewerben“ den übrigen vor, auch wenn einer davon den höheren Score hat. Nach „Bewerben“ fragt der Jobfinder vorher nach, wenn an dieselbe Firma in 90 Tagen schon eine Bewerbung ging, und verschickt nach dem Ja trotzdem.
_Avoid_: Autobewerbung, Massenbewerbung, Bewerbungsversand (als Fachbegriff)

**Probelauf**:
Der Versandmodus, in dem jede automatische Bewerbung samt Anhang an die eigene Adresse des Jobsuchenden geht, mit dem Hinweis, an wen sie gegangen wäre; an eine Firma geht nie eine Mail, Bewerbungsstand und 90-Tage-Regel bleiben unberührt. Der Versand steht auf Aus, Probelauf oder Echt. Schaltet der Jobsuchende auf Echt, gehen die Bewerbungen aus dem Probelauf nach und nach an die Firmen, im Rahmen der Tagesgrenze und nur, solange die Stelle ausgeschrieben ist und der Treffer noch auf „Neu“ oder „Gemerkt“ steht. Das gilt auch für Bewerbungen, die der Jobsuchende im Probelauf mit „Abschicken“ freigegeben hat.
_Avoid_: Testmodus, Trockenlauf, Testlauf (so heißt im Konzept die Vorschau eines Suchprofils, § 4.2)

**Wartende Bewerbung**:
Eine Bewerbung, die der Jobfinder vorbereitet, aber nicht automatisch verschickt hat, weil etwas fehlt oder nicht stimmt: keine Bewerbungsadresse, die Prüfung durch die zweite KI nicht bestanden, eine verlangte Angabe fehlt, eine Regel greift (etwa schon eine Bewerbung an diese Firma in 90 Tagen, oder der Treffer hatte schon ein eigenes Anschreiben) oder es ist unklar, ob eine Mail ankam. Sie steht mit dem Grund unter „Wartet auf dich“ auf der Seite „Bewerbungen“ (ohne Bewerbungsadresse mit dem Grund dafür in einem Satz, etwa „Die Firma will eine Bewerbung über ihr Formular oder Portal“, #365) und einmal in der nächsten Tagesmail (#305), auch eine versandfertige ohne Bewerbungsadresse und bei ausgeschaltetem Versand; der Jobsuchende gibt sie mit „Abschicken“ frei (dann geht sie den Weg einer automatischen Bewerbung mit allen Regeln vor dem Versand), bearbeitet sie, verwirft den Treffer (Stand **Verworfen**; ein Verwerfen nur der Bewerbung gibt es nicht) oder bewirbt sich selbst über den Link. Wartet sie nur, weil die Bewerbungsadresse fehlte, und hat der Treffer inzwischen eine, ist sie beim nächsten Lauf von selbst wieder versandfertig (#325). Auch eine Bewerbung, deren Prüfung bei „Claude-Abo“ seit 4 Stunden auf die geplante Aufgabe wartet, steht mit dem Hinweis „Prüfung seit … offen“ unter „Wartet auf dich“ und einmal in der nächsten Tagesmail (#368); sie bleibt dabei ein offener Auftrag für die geplante Aufgabe, nichts geht über den API-Key, und mit dem Ergebnis verschwindet der Hinweis. Nicht zu verwechseln mit einem wartenden Konto.
_Avoid_: offene Bewerbung, Entwurf, liegengebliebene Bewerbung
