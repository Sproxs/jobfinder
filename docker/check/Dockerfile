# Werkzeug-Image für `composer check` in Cloud-Sitzungen (bin/check-cloud.sh): PHP 8.5 als CLI
# mit denselben Erweiterungen wie das App-Image (Dockerfile im Projektordner), dazu Composer,
# Git und rclone. Kein Nginx, kein Supervisor, kein Projektcode; der Projektordner wird
# beim Lauf eingebunden.
#
# Gebaut mit `docker build --network host` und dem Proxy der Sitzung (HTTPS_PROXY als
# Build-Argument). Dessen CA kommt als Build-Secret `ca` herein und landet nicht im Image.
# Zusätzlicher Build-Kontext `php` = docker/php (php.ini wie im App-Container).

# Version wie im Dockerfile des Projekts; bin/check-cloud.sh liest sie dort aus
ARG RCLONE_VERSION=1.76.0
FROM rclone/rclone:${RCLONE_VERSION} AS rclone

FROM php:8.5-cli-trixie

# apt nur über https: Der Proxy der Cloud-Sitzungen kennt kein reines http.
# mode=0444, weil apt die Downloads als Nutzer _apt ausführt.
RUN --mount=type=secret,id=ca,mode=0444 \
    sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
    && apt_ca="" \
    && if [ -s /run/secrets/ca ]; then apt_ca="-o Acquire::https::CAInfo=/run/secrets/ca"; fi \
    && apt-get $apt_ca update \
    && apt-get $apt_ca install -y --no-install-recommends \
        git unzip \
        libicu-dev libpq-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" intl pcntl pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=rclone /usr/local/bin/rclone /usr/local/bin/rclone
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Dieselben PHP-Einstellungen wie im App-Container; der Build-Kontext `php` ist docker/php
COPY --from=php php.ini /usr/local/etc/php/conf.d/zz-jobfinder.ini

# Läuft unter der UID des Aufrufers, die im Image kein Zuhause hat
ENV COMPOSER_HOME=/tmp/composer \
    HOME=/tmp

WORKDIR /app
