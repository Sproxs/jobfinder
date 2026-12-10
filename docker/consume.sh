#!/bin/sh
# Startet einen Messenger-Consumer für die Container `worker` (Transport async) und
# `scheduler` (Transport scheduler_default), sobald die Datenbank migriert ist.
# Aufruf: jobfinder-consume <transport>
set -e

als_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
}

# Bis zum exec ist diese Shell PID 1 im Container. PID 1 ignoriert SIGTERM ohne eigenen Handler;
# `docker stop` würde dann 10 s warten und den Container hart beenden (Exit 137). Mit dem trap endet
# er sofort. `sleep … & wait` statt `sleep`, weil die Shell einen trap erst nach dem laufenden
# Vordergrundbefehl ausführt, `wait` aber sofort unterbricht.
trap 'exit 143' TERM INT

until als_app bin/console doctrine:migrations:up-to-date --quiet; do
    echo "Warte auf die Datenbank-Migrationen (bin/console doctrine:migrations:migrate) …"
    sleep 5 &
    wait $!
done

# Nach einer Stunde beendet sich der Consumer und Docker startet ihn neu (restart in compose.yaml).
# So lädt er geänderten Code nach und wächst nicht unbegrenzt.
exec setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console messenger:consume "$@" -vv --time-limit=3600 --memory-limit=256M
