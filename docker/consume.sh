#!/bin/sh
# Startet einen Messenger-Consumer für die Container `worker` (Transport async) und
# `scheduler` (Transport scheduler_default), sobald die Datenbank migriert ist.
# Aufruf: jobfinder-consume <transport>
set -e

# Bis zum exec ist diese Shell PID 1 im Container. PID 1 ignoriert SIGTERM ohne eigenen Handler;
# `docker stop` würde dann 10 s warten und den Container hart beenden (Exit 137). Docker schickt
# das Signal nur an PID 1, deshalb beendet der trap auch den gerade laufenden Befehl. Die Befehle
# laufen im Hintergrund mit `wait`, weil die Shell einen trap erst nach einem Vordergrundbefehl
# ausführt, `wait` aber sofort unterbricht.
kind=
trap 'if [ -n "$kind" ]; then kill "$kind" 2>/dev/null || true; fi; exit 143' TERM INT

warten_auf() {
    "$@" &
    kind=$!
    wait "$kind"
}

until warten_auf setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console doctrine:migrations:up-to-date --quiet; do
    echo "Warte auf die Datenbank-Migrationen (bin/console doctrine:migrations:migrate) …"
    warten_auf sleep 5
done

# Nach einer Stunde beendet sich der Consumer und Docker startet ihn neu (restart in compose.yaml).
# So lädt er geänderten Code nach und wächst nicht unbegrenzt.
exec setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console messenger:consume "$@" -vv --time-limit=3600 --memory-limit=256M
