# Gestaltungsregeln

Stand: 01.01.2027 (#345). Diese Regeln legen fest, wie die Webseite im neuen Design aussieht und klingt. Grundlage ist die zweite Fassung des Entwurfs mit der Farbwelt Wald (Entscheidung E1 des PO vom 01.01.2027). Der Entwurf liegt als Dateien in `docs/design/entwurf/`, welche heutige Funktion wohin kommt, steht in `docs/design/funktionen.md`.

Die Regeln gelten. Der Entwurf zeigt sie an Beispielen. Widersprechen sich beide, gehen die Regeln vor; ist eine Frage in keinem von beiden beantwortet, nimm die Lösung, die der Entwurf an ähnlicher Stelle zeigt. Skills unter `.claude/skills/` helfen beim Prüfen (Kontrast, Tastatur, Verständlichkeit), sie ersetzen diese Regeln nicht.

Die Namen in Klammern (`--du`, `.kn` …) sind die des Entwurfs. Die Umsetzung darf eigene technische Namen wählen.

## 1. Passungszeichen

Das Passungszeichen zeigt auf einen Blick, wie gut eine Stelle passt und wo man arbeitet. Es steht an jeder Stelle mit Score, in Listen, Kacheln, auf der Seite der Stelle und im Logo.

- **Der Kreis ist der Jobsuchende.** Er steht immer links und hat die Farbe `--du` (Orange).
- **Die zweite Form ist die Stelle.** Sie hat die Farbe `--job` (helles Grün) und ist nach rechts verschoben.
- **Die Überdeckung ist der Score.** Die Stelle ist um `(1 − Score/100) × Größe` verschoben; die Breite der Überdeckung entspricht also dem Score in Prozent der Größe. Die Überdeckung hat die Farbe `--deck` (dunkles Grün). In ihr steht der Score als Zahl in Weiß, in der Titelschrift, fett, etwa 36 % der Größe hoch.
- **Die Form der Stelle ist das Arbeitsmodell:**
  - **rund** (Kreis) ist Remote,
  - **Bogen** (oben halbrund, unten gerade) ist Hybrid,
  - **eckig** (Quadrat) ist Vor Ort.
- **Ohne Score** (noch nicht bewertet) ist die Stelle um 45 % verschoben, die Zahl fehlt.
- **Ungenaue Arbeitsmodelle:** „Homeoffice möglich“ zeigt den Bogen (teils zu Hause), ein unbekanntes Arbeitsmodell das Quadrat.
- **Für Screenreader** ist das Zeichen ein Bild mit Text: „Score 91 von 100“ bzw. „Noch nicht bewertet“. Die Form allein trägt keine Information, die nicht auch als Text dasteht (Arbeitsmodell steht in den Fakten daneben).
- **Größen** (Kantenlänge einer Form, schmal / breit): Liste 58 / 76 px, kleine Liste 40 / 46 px, Kachel 104 / 132 px, Seite der Stelle 132 / 250 px, Startseite 176 / 340 px, Logo 26 px. Das Zeichen ist 1,45-mal so breit wie hoch.
- **Bewegung:** Beim ersten Erscheinen gleitet die Stelle von rechts in ihre Lage (0,8 s), die Zahl erscheint danach.
- **Gruppen nach Score:** „Passt fast ganz“ ab 85, „Passt gut“ ab 75 (Entscheidung E12), „Passt teilweise“ darunter, „Noch nicht bewertet“ ohne Score.

Eine Erklärung des Zeichens in einem Satz gehört dorthin, wo es zum ersten Mal auftaucht: „Der Kreis bist du, die andere Form ist die Stelle. Die dunkle Fläche ist der Score.“ und „Die Form sagt, wo du arbeitest: rund ist Remote, Bogen ist Hybrid, eckig ist Vor Ort.“

## 2. Farbwelt Wald

Es gibt genau eine Farbwelt: Wald, in hell und dunkel. Der Entwurf enthält zum Vergleich noch andere Farbwelten; sie gelten nicht. Hell oder dunkel folgt dem Gerät, im Kontomenü lässt es sich fest auf hell oder dunkel stellen.

| Rolle | Name im Entwurf | Hell | Dunkel |
|---|---|---|---|
| Jobsuchender, Akzent, Fokusrahmen | `--du` | `#ffab2e` | `#ffab2e` |
| Stelle, gewählte Reiter der Navigation | `--job` | `#a5d8b6` | `#a5d8b6` |
| Überdeckung im Passungszeichen | `--deck` | `#0d4a3b` | `#0d4a3b` |
| Hintergrund | `--bg` | `#ffffff` | `#071a15` |
| Text | `--ink` | `#0a2a22` | `#e5f6ec` |
| Nebentext, Hilfetexte, Platzhalter | `--matt` | `#48645b` | `#a3c4b6` |
| Große Flächen (Bühne, Kacheln, Kopf der Stelle) | `--feld` | `#d8eedf` | `#15402f` |
| Zarte Flächen (Filter, Erklärungen, Kalendertage) | `--zart` | `#f0f8f3` | `#0e2920` |
| Trennlinien | `--linie` | `#d2e2d8` | `#234a3c` |
| Ränder von Feldern, Chips, Schaltern | `--rand` | `#688a7d` | `#76a08f` |
| Navigationsleiste | `--leiste` | `#0d4a3b` | `#0c3328` |
| Knöpfe, Links | `--knopf` | `#0d4a3b` | `#a5d8b6` |
| Text auf gefüllten Knöpfen | `--knopftext` | `#ffffff` | `#05261c` |

Weitere Regeln:

- Text hat auf seinem Hintergrund mindestens 4,5:1 Kontrast, große Schrift und Ränder von Bedienelementen mindestens 3:1. Das gilt in hell und dunkel.
- Auf den festen Farben `--du` und `--job` (auch in dunkel hell) steht dunkle Schrift. Der Entwurf nimmt dafür noch `#2b0a18` aus einer anderen Farbwelt; im Wald ist es `#0a2a22`.
- In der Navigationsleiste steht weiße Schrift, der gewählte Punkt hat am Handy ein Symbol in `--du`/`--job`, am PC eine Pille in `--job` mit dunkler Schrift.
- Bewerbungsstand als Marke: Interessant in `--job`, Beworben in `--knopf` mit `--knopftext`, Gespräch und Angebot in `--du`, Absage durchgestrichen auf `--zart`.
- Farbe trägt nie allein eine Information; daneben steht immer ein Wort oder eine Zahl.

## 3. Schriften

- **Funnel Display** für Überschriften, große Reiter, Titel von Stellen, Zahlen im Kopf und das Logo. Fett (650 bis 800), leicht enge Laufweite (−0,01 bis −0,03 em), Umbruch ausgeglichen (`text-wrap: balance`).
- **Funnel Sans** für alles andere. Grundschrift 17 px mit Zeilenhöhe 1,5, Gewicht 400; Beschriftungen und Knöpfe 650.
- Beide Schriften stehen unter der SIL Open Font License und kommen vom eigenen Server, nicht von Google (#346). Der Entwurf lädt sie noch von Google Fonts; das gilt nur für den Entwurf.
- **Größen** (schmal / breit): `h1` 36 / 60 px, `h2` 25 / 31 px, `h3` 18 px, große Reiter 20 / 46 px, Titel einer Stelle in der Liste 19 / 23 px, in der Kachel 25 / 29 px. Kleinste Schrift 13 px (Beschriftung der Navigation am Handy), sonst nicht unter 15 px.
- Zahlen in Tabellen und Kalendern mit gleich breiten Ziffern (`tabular-nums`).

## 4. Bedienbares ist rund, Flächen sind eckig

Das ist die wichtigste Formregel nach dem Passungszeichen. Wer eine Rundung sieht, kann drücken.

- **Rund** (Pille oder Kreis) ist alles, was man bedient: Knöpfe (`.kn`, Radius 23 px), Chips (22 px), einzeilige Eingabefelder und Auswahllisten (23 px), Schalter, Radiopunkte, Pfeilknöpfe, der Konto-Knopf mit den Initialen, die Punkte der Navigation am PC.
- **Eckig** (Radius 0) ist alles, was nur Fläche ist: Kacheln, Bühne, Kopf der Stelle, Filterkasten, Erklärungen, Dialogblätter, Meldungen, Tabellen, Marken der Pro-und-Contra-Spalten. Auch mehrzeilige Textfelder sind eckig, weil sie eine Fläche zum Schreiben sind.
- Ausnahme: die Form der Stelle im Passungszeichen folgt dem Arbeitsmodell, nicht dieser Regel.
- **Knöpfe:** Umriss in `--knopf` auf transparentem Grund; beim Überfahren gefüllt. Der Hauptknopf einer Ansicht ist gefüllt (`.kn.haupt`), höchstens einer je Ansicht. Ein angeschalteter Zustand (z. B. „Gemerkt“) ist in `--job` gefüllt und hat `aria-pressed`. Leise Knöpfe (`.kn.leise`) ohne Umriss für Nebenaktionen wie „Verwerfen“.
- **Textknöpfe** (`.textkn`) sind unterstrichen, die Unterstreichung in `--du`.
- **Symbole** sind Linien mit 2,2 px Stärke und eckigen Enden, 20 px groß, immer mit Text daneben oder einem `aria-label`.
- **Fokus:** 3 px Rahmen in `--du` mit 3 px Abstand, an allem, was bedienbar ist.
- **Trefferfläche:** mindestens 44 × 44 px, Knöpfe und Felder 46 px hoch.
- **Linien:** 1,5 px in `--linie` trennen Zeilen in Listen; Ränder von Bedienelementen 1,5 px in `--rand` bzw. `--knopf`.

## 5. Aufbau und Abstände

- **Zwei Breiten.** Die Grenze liegt bei 900 px Breite der App. Darunter ist die Navigation unten (Symbol und Wort), darüber oben als Leiste mit Logo, Punkten als Pillen und dem Konto-Knopf rechts.
- **Navigation:** Heute, Stellen, Bewerbungen, Mein Profil. Einstellungen, Status, Konten, Darstellung, Datenschutz und Abmelden liegen im Kontomenü.
- **Inhaltsbreite** höchstens 1240 px, mittig. Seitenrand 18 px schmal, 32 px breit. Reine Textspalten (Formulare, Anschreiben) höchstens 720 px.
- **Abstandsstufen:** 4, 8, 12, 16, 18, 26, 36, 44 px schmal; breit wächst der Abstand zwischen großen Abschnitten auf 38 bis 72 px. Innerhalb eines Bausteins 8 bis 16 px, zwischen Bausteinen einer Gruppe 12 bis 18 px, zwischen Gruppen 26 px (breit 38 px), zwischen Spalten 44 px (breit 72 px).
- **Listen** sind Zeilen mit Trennlinie oben, keine Karten mit Schatten. Schatten gibt es nicht.
- **Kacheln** (Fläche in `--feld`, eckig, 20 / 28 px Innenabstand) nur für die besten Treffer oben in einer Liste.
- **Reiter** sind große Wörter in Funnel Display; der gewählte hat eine 5 / 7 px dicke Linie in `--du` darunter und eine Zahl hochgestellt.
- **Dialoge** kommen am Handy als Blatt von unten, am PC mittig (560 px breit). Das Kontomenü öffnet am PC oben rechts (340 px).
- **Meldungen** erscheinen unten (am PC unten rechts, 520 px breit) in umgekehrten Farben (`--ink` auf `--bg`), mit „Rückgängig“, wo es etwas rückgängig zu machen gibt.
- **Aktionsleiste** auf der Seite einer Stelle: unten fest, Hauptknopf breiter als die anderen.
- Nichts ist breiter als der Bildschirm, auch nicht bei 340 px Breite; breite Tabellen scrollen in ihrem eigenen Kasten.
- **Bewegung** ist kurz und weich (Kurve `cubic-bezier(.16, 1, .3, 1)`, 0,15 s für Farbwechsel, 0,25 s für Dialoge, 0,5 bis 0,8 s fürs Passungszeichen). Wer reduzierte Bewegung eingestellt hat, bekommt keine Gleit- und Einblendeffekte.

## 6. Ton der Texte

- **Du**, freundlich und direkt, wie heute schon auf der Webseite. Der Jobfinder spricht von sich in der dritten Person („Der Jobfinder verschickt …“), nicht als „wir“.
- **Kurz.** Ein Gedanke pro Satz. Überschriften sind Wörter oder kurze Sätze, keine Werbung.
- **Fachwörter aus dem Glossar** (`CONTEXT.md`): Stelle, Treffer, Score, Suchprofil, Bewerbung, Bewerbungsstand. Keine englischen Wörter, wo es ein deutsches gibt, keine technischen Begriffe (kein „Job“, kein „Request“, kein „Match“).
- **Konkret statt allgemein.** Gründe nennen Zahlen und Vergleich: „68 km entfernt, dein Umkreis ist 40 km“, „38.000 € liegen unter deinem Mindestgehalt von 52.000 €“.
- **Knöpfe sagen, was passiert:** Verb oder Ergebnis („Merken“, „Bewerben“, „Key löschen“), nie „OK“ oder „Ja“.
- **Rückfragen** vor Folgenreichem: Titel als Frage („Postfach löschen?“), ein bis zwei Sätze zu den Folgen („Danach kann der Jobfinder keine Bewerbungen mehr verschicken.“), Bestätigungsknopf wiederholt die Aktion („Postfach löschen“).
- **Meldungen** nach einer Aktion sind kurz und im Perfekt oder als Zustand: „Gespeichert“, „Bewerbung gestoppt“, „Versand ist aus“.
- **Leerzustände** sagen, warum es leer ist, und bieten den nächsten Schritt als Knopf an, wenn man etwas tun kann (z. B. „Filter entfernen“).
- **Fehler** sagen, was nicht ging und was man tun kann. Keine Schuldzuweisung, keine Ausrufezeichen, keine Emojis.
- Zahlen mit deutschem Format: `68.000 €`, `01.01.2027`, `10:00`.
- Jeder Hinweis, jeder Leerzustand und jede Fehlermeldung der heutigen Seiten bleibt im neuen Design erhalten; der Wortlaut darf diesen Regeln angepasst werden, der Inhalt nicht.

## 7. Beispieldaten

Entwurf, Screenshots und Tests zeigen nur erfundene Daten: erfundene Firmen, Personen mit erfundenen Namen (z. B. „Erika Beispiel“), Mailadressen unter `.example`. Das Repo ist öffentlich.

## 8. Umsetzung

Technischer Aufbau seit #346. Bis zum Umschalten (#361) liegen altes und neues Design nebeneinander.

- **Schalter:** „Neues Design ansehen“ in den Einstellungen, nur für Admins. Er gilt je Gerät (Cookie mit HMAC, ohne Angaben zum Konto), auch auf der Anmeldung und den Seiten ohne Anmeldung. Ist jemand angemeldet, der kein Admin ist, gilt das alte Design, auch mit Cookie (`App\Service\Design\NeuesDesign`).
- **Vorlagen:** Neue Vorlagen liegen unter `templates/neu/` mit demselben Pfad wie die alten. Ist das neue Design aktiv, lädt Twig die neue Fassung, sonst die alte (`App\Twig\NeuesDesignLoader`); auch `base.html.twig` wird so zu `neu/base.html.twig`. Eine alte Seite ohne neue Fassung erscheint deshalb im neuen Rahmen. Controller gibt es nur einmal.
- **Rahmen** (`templates/neu/base.html.twig`): Kopfleiste mit Logo, Navigation (Heute, Stellen, Bewerbungen, Mein Profil), „+ Stelle“ und Kontomenü; darunter die Reiter des Bereichs als Links. Bis die Seiten ihre neue Fassung haben, führen „Heute“ und „Stellen“ zur Seite „Stellen“ (Reiter „Neu“, „Gemerkt“ und „Aussortiert“, #347), „Mein Profil“ hat die Reiter „Lebenslauf“, „Suchprofile“ und „Unterlagen“. Fehler stehen oben im Inhalt, Erfolge als Meldung unten. Seiten ohne Anmeldung haben nur Logo, Inhalt und den Link „Anbieter und Datenschutz“.
- **Kontomenü:** ein `<details>`, das ohne JavaScript auf- und zugeht; mit JavaScript schließt es auch bei Escape und bei einem Klick daneben. „Abmelden“ und „Darstellung“ sind Formulare. Die Darstellung gilt je Gerät (Cookie), ohne Wahl folgt sie dem Gerät.
- **Stylesheets:** `assets/styles/neu/farben.css` (alle Farben, `light-dark(hell, dunkel)`), `grundlagen.css` (Schriften und Bausteine) und `rahmen.css`. Jeder Bereich bekommt ein eigenes Stylesheet unter `assets/styles/neu/`, eingebunden im Block `stylesheets_bereich` seiner neuen Vorlagen, damit Tickets sich nicht in die Quere kommen. Bis zum Umschalten lädt der neue Rahmen auch `app.css` für alte Seiten; `farben.css` setzt deren Farben auf die Farbwelt Wald um. Technische Namen weichen vom Entwurf ab, wo `app.css` denselben Namen anders nutzt: `--gross` statt `--feld`, `--umriss` statt `--rand`.
- **Schriften:** Funnel Display und Funnel Sans liegen als variable WOFF2-Dateien (Latein und erweitertes Latein) unter `assets/fonts/`, mit Lizenz (`OFL.txt`) und Herkunft (`HERKUNFT.md`).
- **Seite „Stellen“** (#347): `templates/neu/trefferliste/liste.html.twig` (Reiter „Neu“ und „Gemerkt“, der Stand steht in der Adresse) und `templates/neu/sichtung/liste.html.twig` (Reiter „Aussortiert“: selbst verworfene Treffer und an den Suchprofilen gescheiterte Sichtungen), eine Stelle der Liste in `templates/neu/trefferliste/_stelle.html.twig`, Stylesheet `assets/styles/neu/stellen.css`. Die Seite setzt ihre Reiter mit Zählern im Block `bereichskopf` des Rahmens. Suche, Filter und Sortierung sind ein GET-Formular, aktive Filter sind Chips als Links ohne diesen Filter; „Filter“ und „Zeichen erklärt“ sind `<details>` und gehen ohne JavaScript. „Weitere laden“ ist ein Link mit `seite=N`, der die ersten N Seiten zeigt und zur ersten neuen Stelle springt.
- **Bausteine** (`templates/neu/_bausteine.html.twig`): Makros für Passungszeichen, Reiter, Schalter, Auslöser eines Dialogs und Meldung mit „Rückgängig“; der Dialog selbst ist `templates/neu/_dialog.html.twig`. Knöpfe (`kn`, `kn haupt`, `kn leise`, `kn nur-symbol`, `textkn`), Chips (`chip`) und Felder (`feld`, `beschriftung`, `hilfe`) sind Klassen. Ein Dialog hat immer eine eigene Seite als Ersatz ohne JavaScript; der Auslöser ist ein Link dorthin.
