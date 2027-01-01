# Entwurf des neuen Designs

Zweite Fassung des Entwurfs mit der Farbwelt Wald (Entscheidung E1 des PO vom 01.01.2027), als Dateien übernommen am 01.01.2027 (#345). Die Regeln, die aus dem Entwurf folgen, stehen in `../regeln.md`; sie gehen vor, wenn der Entwurf etwas anders zeigt.

Alle Daten im Entwurf sind erfunden: Firmen, Personen („Erika Beispiel“), Mailadressen unter `.example`, Gehälter und Termine.

## Dateien

| Datei | Inhalt |
|---|---|
| `vorlage.html` | Aufbau aller Seiten und Dialoge, mit Platzhaltern `[[…]]` für wiederkehrende Bausteine und `{{ … }}` für Werte aus `logik.js` |
| `stil.css` | Alle Stile, Farbwelten als CSS-Variablen in `.app[data-farbe=…]` |
| `daten.js` | Erfundene Stellen und Bewerbungen |
| `logik.js` | Verhalten zum Durchklicken (Reiter, Filter, Dialoge, Meldungen), dazu die Seite „Abgleich“ mit allen heutigen Funktionen und ihrem neuen Ort |
| `icons.py` | Pfade der Symbole |
| `bauen.py` | Setzt alles zu `project/Main.dc.html` zusammen |
| `project/Main.dc.html`, `project/canvas.json` | Der gebaute Entwurf |

Neu bauen, aus diesem Ordner: `python3 bauen.py`. Das Ergebnis ist Byte für Byte gleich der eingecheckten `project/Main.dc.html`, solange sich die Quellen nicht ändern.

## Ansehen

`project/Main.dc.html` ist für die Artefakt-Umgebung von claude.ai gebaut (Bausteine `sc-if`, `sc-for` und die Klasse `DCLogic` kommen von dort) und läuft nicht als einzelne Datei im Browser. Zum Nachschlagen genügen `vorlage.html` und `stil.css`; wie eine Seite aussieht, zeigen die Screenshots der Tickets aus dem Meilenstein „M9 – Neues Design“.

Der Entwurf lädt die Schriften von Google Fonts. Die Webseite selbst liefert sie vom eigenen Server aus (#346).

## Was nicht übernommen ist

- die erste Fassung (andere Farben und Anordnung, vom PO nicht gewählt),
- Hilfsskripte aus der Entstehung des Entwurfs (Screenshots, Prüfläufe in der Artefakt-Umgebung, Anlegen der Tickets); sie hängen an Pfaden dieser Umgebung und gehören nicht zur Gestaltung.
