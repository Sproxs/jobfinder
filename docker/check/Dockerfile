# Werkzeug-Image für `composer check` in Cloud-Sitzungen (bin/check-cloud.sh): PHP 8.5 als CLI
# mit denselben Erweiterungen wie das App-Image (Dockerfile im Projektordner), dazu Composer,
# Git, rclone, qpdf (Bewerbungsmappe, #217) und der PostgreSQL-Client. Kein Nginx, kein Supervisor, kein Projektcode; der Projektordner wird
# beim Lauf eingebunden.
#
# Gebaut mit `docker build --network host` und dem Proxy der Sitzung (HTTPS_PROXY als
# Build-Argument). Dessen CA kommt als Build-Secret `ca` herein und landet nicht im Image.
# Zusätzlicher Build-Kontext `php` = docker/php (php.ini wie im App-Container).

# Version wie im Dockerfile des Projekts; bin/check-cloud.sh liest sie dort aus
ARG RCLONE_VERSION=1.76.0
FROM rclone/rclone:${RCLONE_VERSION} AS rclone

# PostgreSQL-Client 18 (pg_dump, pg_restore, psql) wie im App-Image (POSTGRES_CLIENT_VERSION im
# Dockerfile des Projekts): tests/Service/Backup/PostgresWiederherstellungTest.php sichert und spielt
# die Test-Datenbank damit zurück. Das PGDG-Repository ist in Cloud-Sitzungen gesperrt, deshalb
# kommen die drei Programme samt libpq aus dem offiziellen Image (ebenfalls Debian trixie).
FROM postgres:18-trixie AS postgres
RUN mkdir -p /pgclient/bin /pgclient/lib \
    && cp /usr/lib/postgresql/18/bin/pg_dump /usr/lib/postgresql/18/bin/pg_restore /usr/lib/postgresql/18/bin/psql /pgclient/bin/ \
    && cp -L "$(ldconfig -p | awk '/libpq\.so\.5 / { print $NF; exit }')" /pgclient/lib/libpq.so.5

FROM php:8.5-cli-trixie

# apt nur über https: Der Proxy der Cloud-Sitzungen kennt kein reines http.
# mode=0444, weil apt die Downloads als Nutzer _apt ausführt.
# libreadline, liblz4 und libzstd brauchen psql und pg_dump; libpq 18 liegt in /usr/local/lib und
# geht damit der libpq 17 aus Debian vor (wie im App-Image nutzt auch pdo_pgsql dann libpq 18).
COPY --from=postgres /pgclient/bin/ /usr/local/bin/
COPY --from=postgres /pgclient/lib/ /usr/local/lib/
RUN --mount=type=secret,id=ca,mode=0444 \
    sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
    && apt_ca="" \
    && if [ -s /run/secrets/ca ]; then apt_ca="-o Acquire::https::CAInfo=/run/secrets/ca"; fi \
    && apt-get $apt_ca update \
    && apt-get $apt_ca install -y --no-install-recommends \
        git unzip qpdf \
        libicu-dev libpng-dev libpq-dev libzip-dev \
        libreadline8t64 liblz4-1 libzstd1 \
    && docker-php-ext-install -j"$(nproc)" gd intl pcntl pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* \
    && ldconfig \
    && qpdf --version \
    && pg_dump --version | grep -q ' 18\.' && pg_restore --version | grep -q ' 18\.' && psql --version | grep -q ' 18\.'

COPY --from=rclone /usr/local/bin/rclone /usr/local/bin/rclone
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Dieselben PHP-Einstellungen wie im App-Container; der Build-Kontext `php` ist docker/php
COPY --from=php php.ini /usr/local/etc/php/conf.d/zz-jobfinder.ini

# Läuft unter der UID des Aufrufers, die im Image kein Zuhause hat
ENV COMPOSER_HOME=/tmp/composer \
    HOME=/tmp

WORKDIR /app
