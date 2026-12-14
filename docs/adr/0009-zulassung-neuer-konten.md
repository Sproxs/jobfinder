# Zulassung neuer Konten durch den Admin

Seit ADR 0007 ist der Jobfinder eine offene Beta: Wer den Link findet, registriert sich, bestätigt seine E-Mail und legt los; für jedes Konto laufen BA-Abfragen, Sichten und (mit Key oder KI-Freigabe) LLM-Calls. E1 hatte eine Freischaltung durch den Admin ausdrücklich abgelehnt. Der PO will vorerst sehen und entscheiden, wer den Server belastet, bevor ein neues Konto Abfragen und Calls auslöst. Vom PO am 14.12.2026 entschieden (#198, im Issue und im Grilling am selben Tag); das ändert ADR 0007 E1:

- **Z1 Zulassung:** Neue Konten muss vorerst ein Admin zulassen. Begriff **Zugelassenes Konto** (Glossar), nicht „freigegeben“ (das ist die KI-Freigabe, ADR 0008) und nicht „bestätigt“ (das ist die E-Mail, ADR 0007 E2). Ein bestätigtes, noch nicht zugelassenes Konto ist **wartend**.
- **Z2 Schalter:** Admin-Schalter „Neue Konten müssen zugelassen werden“ in den Einstellungen neben „Registrierung offen/zu“, Standard an. Aus heißt offene Beta wie bisher: Ein Konto ist mit dem Bestätigen der E-Mail zugelassen. Umschalten ändert bestehende wartende Konten nicht.
- **Z3 Bestand:** Bestehende bestätigte Konten (auch die zwischen dem Öffnen der Registrierung und #198) gelten als zugelassen, ebenso jeder Admin und das erste Konto einer frischen Instanz. Für Admins gilt das im Code, nicht nur über die Migration: Ein Admin wartet nie, auch ohne `zugelassen_am` (etwa nach einer Ernennung über die Datenbank); er ruht nicht, erscheint nicht unter „Warten auf Zulassung“ und lässt sich weder ablehnen noch per Frist löschen.
- **Z4 Wartendes Konto:** Es kann sich anmelden und alles einrichten: Kandidatenprofil, Suchprofile, Passwort, eigener API-Key samt Prüfaufruf bei Anthropic über diesen Key, Konto löschen. Abfragen, Sichten und LLM-Calls (außer der Key-Prüfung) laufen erst nach der Zulassung, wie in der Löschfrist. „Stelle hinzufügen“ (Text und URL) ist gesperrt. Jede Seite zeigt einen Hinweis.
- **Z5 Mail an die Admins:** Wird ein Konto wartend, während kein anderes wartet, bekommt jeder Admin außerhalb der Löschfrist eine Mail mit Link zur Seite „Konten“. Weitere wartende Konten zeigt nur die Zahl am Navigationslink, bis alle abgearbeitet sind.
- **Z6 Zulassen und Ablehnen** auf der Seite „Konten“: Zulassen schickt dem Jobsuchenden eine Mail, ein neues Sichten holt nach, was bisher nicht lief. Ablehnen löscht das wartende Konto sofort endgültig, ohne Löschfrist, mit kurzer Mail mit festem Text ohne Begründung.
- **Z7 Frist:** Wartende Konten werden 30 Tage nach der Bestätigung der E-Mail automatisch endgültig gelöscht, mit derselben Mail wie beim Ablehnen. Verfällt ein wartendes Konto in 7 Tagen, bekommen die Admins eine Sammelmail, höchstens eine am Tag.
- **Z8 Umfang:** Eine Zulassung zurücknehmen, zugelassene Konten sperren oder Konten zum Admin machen gehört nicht dazu.

Der Grund: Jedes Konto kostet Abfragen bei der BA, Rechenzeit im einen Worker und, über die KI-Freigabe, Geld des Betreibers. Solange niemand weiß, wie viel der Server trägt (ADR 0007 E7), will der PO wissen, wer dazukommt. Einrichten darf ein wartendes Konto trotzdem schon, damit es nach der Zulassung sofort Treffer bekommt; was es einrichtet, löst bis dahin nichts aus.

## Considered Options

- **Offene Beta ohne Zulassung (ADR 0007 E1, bisher):** kein Handgriff des Betreibers. Bleibt als Schalterstellung „aus“ erhalten; vorerst nicht der Standard.
- **Anmeldung erst nach der Zulassung:** einfacher, weil nichts gesperrt werden muss. Vom PO verworfen, weil das Konto dann erst nach der Zulassung eingerichtet würde und der erste Abruf sich verzögert.
- **Ablehnen mit Löschfrist oder Begründung:** Vom PO verworfen; ein abgelehntes Konto hat nichts zu retten, und eine Begründung lädt zu Diskussionen ein.
- **Mail an die Admins bei jedem wartenden Konto:** Vom PO verworfen; die Zahl am Navigationslink reicht, solange noch eines wartet.

## Consequences

- **Neue Daten:** `Jobsuchender.zugelassen_am` (null bei bestätigtem Konto = wartend) und `zulassung_erinnert_am` (Erinnerung je Konto nur einmal), die Einstellungen `zulassung_noetig` (fehlt = an) und `zulassung_erinnert_tag` (höchstens eine Sammelmail am Tag). Die Migration setzt `zugelassen_am` für alle bestätigten Konten auf `bestaetigt_am`, für Admins ohne Bestätigung auf `registriert_am`. Die Spalten sind optional, damit die Version davor während des Deployments weiter schreiben kann (Konzept § 4.10); ein Konto, das sie in diesem Moment bestätigt, ist danach wartend.
- **Ruhen wie in der Löschfrist:** Jede Stelle im Code, die die Löschfrist prüft (Abfragen aus Suchprofilen, Sichten nach dem Zuordnen, neues Sichten, `app:sichten`, LLM-Calls, Nachholen der Bewertungen), prüft auch die Zulassung. Ein wartendes Konto fragt die KI-Freigabe nicht an; die Kontenliste zeigt es bis zur Zulassung nicht, eine Anfrage bliebe dort unsichtbar.
- **Endgültige Löschung ohne Frist:** Ablehnen und Ablauf der 30 Tage nutzen denselben Ablauf wie die endgültige Löschung nach der Löschfrist (Sitzungen, Suchdaten in `QuellenLauf` und `AbfrageAnzeige` nur dieses Kontos, Fremdschlüssel). Die Adresse ist danach wieder frei. In Backups bleiben die Daten bis zu deren Rotation.
- **Mails:** Ohne eingerichteten Mailversand lassen sich Konten trotzdem zulassen und ablehnen; die Seite sagt, dass keine Mail rausging. Die Mail an die Admins und die Erinnerung entfallen dann; die Erinnerung kommt mit dem ersten Lauf, nachdem der Mailversand eingerichtet ist.
- **Datenschutz:** Der Betreiber sieht die E-Mail-Adresse neuer Konten (auch per Mail) und entscheidet über die Zulassung; abgelehnte und nicht zugelassene Konten werden gelöscht. Die Datenschutzerklärung nennt das; den Rechtstext prüft der PO.
- **Last für den Admin:** Jedes neue Konto braucht einen Handgriff, sonst verfällt es nach 30 Tagen. Der Schalter macht das jederzeit rückgängig.
