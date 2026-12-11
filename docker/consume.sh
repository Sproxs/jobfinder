#!/bin/sh
# Startet einen Messenger-Consumer für die Container `worker` (Transport async) und
# `scheduler` (Transport scheduler_default), sobald die Datenbank migriert ist.
# Aufruf: jobfinder-consume <transport>
set -e

# Eigene Signal-Handler bis zum exec. In compose.yaml und compose.prod.yaml ist docker-init PID 1
# (init: true) und reicht das Signal an diese Shell weiter. Ohne init (z. B. `docker run`) ist die
# Shell selbst PID 1; PID 1 ignoriert Signale ohne eigenen Handler, `docker stop` würde dann 10 s
# warten und den Container hart beenden (Exit 137). Das Image erbt von php-fpm STOPSIGNAL SIGQUIT,
# deshalb auch QUIT. Das Signal erreicht nur diese Shell, deshalb beendet der trap auch den gerade
# laufenden Befehl. Die Befehle laufen im Hintergrund
# mit `wait`, weil die Shell einen trap erst nach einem Vordergrundbefehl ausführt, `wait` aber
# sofort unterbricht.
kind=
beenden() {
    if [ -n "$kind" ]; then kill "$kind" 2>/dev/null || true; fi
    exit "$1"
}
trap 'beenden 130' INT
trap 'beenden 131' QUIT
trap 'beenden 143' TERM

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
