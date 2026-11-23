#!/bin/sh
# Bereitet das eingebundene Projekt vor und startet dann den eigentlichen Befehl.
set -e

als_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
}

if [ ! -f vendor/autoload_runtime.php ]; then
    als_app composer install --no-interaction --prefer-dist
fi

exec "$@"
