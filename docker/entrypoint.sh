#!/bin/sh
# Bereitet das eingebundene Projekt vor und startet dann den eigentlichen Befehl.
set -e

als_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
}

# Marker für den Healthcheck in compose.yaml: entsteht erst, wenn composer install samt
# auto-scripts (cache:clear, assets:install, importmap:install) durch ist. Er liegt im
# Container, nicht im eingebundenen Projektordner, und wird bei jedem Start neu gesetzt.
bereit=/tmp/jobfinder-bereit
rm -f "$bereit"

if [ ! -f vendor/autoload_runtime.php ]; then
    als_app composer install --no-interaction --prefer-dist
fi

touch "$bereit"

exec "$@"
