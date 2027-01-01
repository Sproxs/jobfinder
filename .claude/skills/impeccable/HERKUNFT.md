# Herkunft: impeccable

- **Quelle:** https://github.com/pbakaus/impeccable, Ordner `.claude/skills/impeccable` (die dort fertig gebaute Fassung für Claude Code; der Quelltext liegt im Ordner `skill/`)
- **Commit:** `b6ac55db8e4d880695f2a5f03dc39e9facf0e839` (01.01.2027), Skill-Version 4.13.24, übernommen am 01.01.2027 (#345)
- **Lizenz:** Apache License 2.0, Text in `LICENSE`, Hinweise Dritter in `NOTICE.md` (beide aus dem Wurzelordner des Originals, unverändert)
- **Weggelassen:**
  - der Ordner `scripts/` (Startprogramm `impeccable` und `impeccable.cmd`, Browser-Skripte, Schriftenverzeichnis). Das Startprogramm lädt eine fertige Programmdatei aus dem Netz und führt sie aus (#345, Regel 4). Die Anleitungen funktionieren auch ohne: `SKILL.md` beschreibt dafür den Weg „Launcher unavailable“.
  - die Subagenten aus `.claude/agents/impeccable-*.md` des Originals. Für ihr Fehlen hat der Skill die Ersatzanleitungen unter `reference/degraded/`.
- **Geändert:** `SKILL.md` hat direkt nach dem Kopf einen Hinweis für den Jobfinder (als „nicht im Original“ gekennzeichnet): Ordner `scripts/` fehlt, gleich den Weg ohne Startprogramm nehmen, keine Hooks, nichts nachladen, die Gestaltung steht in `docs/design/`, keine Designfragen an den Nutzer. Sonst sind `SKILL.md` und `reference/` unverändert.
- **Enthält Programme:** nein, nur Text. Einige Anleitungen nennen Befehle mit `scripts/impeccable`; die gibt es hier nicht, sie laufen ins Leere.

Die Gestaltung des Jobfinders steht in `docs/design/` fest. Der Skill hilft beim Prüfen, er ersetzt sie nicht (siehe `CLAUDE.md`, „Gestaltung“).
