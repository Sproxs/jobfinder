#!/bin/sh
# Startet einen Messenger-Consumer für die Container `worker` (Transport async) und
# `scheduler` (Transport scheduler_default), sobald die Datenbank migriert ist.
# Aufruf: jobfinder-consume <transport>
set -e

als_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
}

until als_app bin/console doctrine:migrations:up-to-date --quiet; do
    echo "Warte auf die Datenbank-Migrationen (bin/console doctrine:migrations:migrate) …"
    sleep 5
done

# Nach einer Stunde beendet sich der Consumer und Docker startet ihn neu (restart in compose.yaml).
# So lädt er geänderten Code nach und wächst nicht unbegrenzt.
exec setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console messenger:consume "$@" -vv --time-limit=3600 --memory-limit=256M
