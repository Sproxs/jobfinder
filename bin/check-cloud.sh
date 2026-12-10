#!/usr/bin/env bash
# Führt `composer check` in einer Cloud-Sitzung aus, ohne den Umweg über die CI.
#
# Die Sitzung hat nur PHP 8.3 und keinen laufenden Docker-Daemon; Zip-Downloads von GitHub
# sind gesperrt. Das Skript
#   1. startet bei Bedarf den Docker-Daemon,
#   2. baut das Werkzeug-Image docker/check/Dockerfile (PHP 8.5, Erweiterungen wie im
#      App-Image, rclone in der Version aus dem Dockerfile), sofern es noch fehlt,
#   3. füllt den Composer-Cache per Git (bin/composer-cache-aus-git.sh),
#   4. startet PostgreSQL 18 unter eigenem Projektnamen ohne festen Host-Port,
#   5. führt darin `composer install` und `composer check` aus und räumt danach auf.
#
# Aufruf aus dem Projektordner (auch aus einem Git-Arbeitsbaum): bin/check-cloud.sh
# Weitere Argumente gehen an `composer`, Standard ist `check`; z. B. bin/check-cloud.sh test.
# Mehrere Läufe aus verschiedenen Arbeitsbäumen dürfen gleichzeitig laufen: Jeder Lauf hat
# eigenen Projektnamen, eigene Datenbank und einen zufälligen Host-Port; Image und
# Composer-Cache werden geteilt.

set -euo pipefail

start=$SECONDS
projekt_dir=$(cd "$(dirname "$0")/.." && pwd)
cd "$projekt_dir"

if [ $# -eq 0 ]; then
    set -- check
fi

geteilt_dir=${XDG_CACHE_HOME:-$HOME/.cache}/jobfinder-check
mkdir -p "$geteilt_dir/composer/files"

# 1. Docker-Daemon. flock verhindert, dass zwei Läufe gleichzeitig einen starten.
docker_starten() {
    if docker info >/dev/null 2>&1; then
        return 0
    fi
    echo "Starte Docker-Daemon (Log: $geteilt_dir/dockerd.log)"
    # Eigene Sitzung, damit der Daemon das Skript überlebt; ohne die Sperre (FD 9),
    # sonst hielte er sie für immer.
    setsid nohup dockerd >"$geteilt_dir/dockerd.log" 2>&1 9>&- &
    for _ in $(seq 1 60); do
        if docker info >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    echo "Docker-Daemon startet nicht, siehe $geteilt_dir/dockerd.log" >&2
    exit 1
}
# Befehl bis zu dreimal versuchen, mit 15 s und 30 s Pause. Docker Hub antwortet bei
# anonymen Pulls gelegentlich mit 429 (Too Many Requests); der nächste Versuch geht meist.
mit_wiederholung() {
    local versuch
    for versuch in 1 2 3; do
        if "$@"; then
            return 0
        fi
        if [ "$versuch" -lt 3 ]; then
            echo "Fehlgeschlagen (Versuch $versuch von 3), neuer Versuch in $((versuch * 15)) s: $1 $2" >&2
            sleep $((versuch * 15))
        fi
    done
    return 1
}

exec 9>"$geteilt_dir/dockerd.lock"
flock 9
docker_starten
flock -u 9

# 2. Werkzeug-Image. Der Tag hängt an Dockerfile, php.ini und rclone-Version; ändert sich
# eins davon, entsteht ein neues Image.
rclone_version=$(sed -n 's/^ARG RCLONE_VERSION=//p' Dockerfile)
if [ -z "$rclone_version" ]; then
    echo "RCLONE_VERSION nicht im Dockerfile gefunden" >&2
    exit 1
fi
image_hash=$(cat docker/check/Dockerfile docker/php/php.ini | sha1sum | cut -c1-12)
image="jobfinder-check:${image_hash}-rclone${rclone_version}"

# CA-Bündel des Proxys (in Cloud-Sitzungen über SSL_CERT_FILE gesetzt)
ca_bundle=${SSL_CERT_FILE:-/etc/ssl/certs/ca-certificates.crt}

if ! docker image inspect "$image" >/dev/null 2>&1; then
    echo "Baue $image"
    build_args=(--build-arg "RCLONE_VERSION=$rclone_version")
    for variable in HTTPS_PROXY https_proxy NO_PROXY no_proxy; do
        if [ -n "${!variable:-}" ]; then
            build_args+=(--build-arg "$variable=${!variable}")
        fi
    done
    if [ -s "$ca_bundle" ]; then
        build_args+=(--secret "id=ca,src=$ca_bundle")
    fi
    mit_wiederholung docker build --network host --progress plain \
        "${build_args[@]}" \
        --build-context php=docker/php \
        -t "$image" -f docker/check/Dockerfile docker/check
fi

# 3. Composer-Cache aus Git (vorhandene Pakete werden übersprungen)
bin/composer-cache-aus-git.sh "$geteilt_dir/composer/files"

# 4. Datenbank unter eigenem Projektnamen: Arbeitsbaum + Prozess-ID
projekt="jobfinder-check-$(printf '%s' "$projekt_dir" | sha1sum | cut -c1-8)-$$"
compose=(docker compose -p "$projekt" -f docker/check/compose.yaml)

export CHECK_IMAGE="$image"
export CHECK_PROJEKT_DIR="$projekt_dir"
export CHECK_COMPOSER_CACHE="$geteilt_dir/composer"
export CHECK_UID CHECK_GID
CHECK_UID=$(id -u)
CHECK_GID=$(id -g)
if [ -s "$ca_bundle" ]; then
    export CHECK_CA_BUNDLE="$ca_bundle"
fi

# Aufräumen auch bei Abbruch: Container, Netz und Datenbank dieses Laufs
trap '"${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true' EXIT

echo "Starte Datenbank ($projekt)"
mit_wiederholung "${compose[@]}" up -d --wait --quiet-pull db
CHECK_DB_PORT=$("${compose[@]}" port db 5432 | cut -d: -f2)
export CHECK_DB_PORT

# 5. Abhängigkeiten und Prüfung im Werkzeug-Image
status=0
"${compose[@]}" run --rm -T check sh -c '
    composer install --no-interaction --no-progress --prefer-dist \
        && composer "$@"
' sh "$@" || status=$?

dauer=$((SECONDS - start))
if [ "$status" -eq 0 ]; then
    echo "check-cloud: grün nach ${dauer}s"
else
    echo "check-cloud: rot (Exit $status) nach ${dauer}s" >&2
fi
exit "$status"
