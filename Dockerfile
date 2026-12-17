# Ein Dockerfile, vier Stufen (dazu rclone, siehe unten):
# - base:  offizielles PHP-Image (PHP-FPM, mit Compiler) samt Erweiterungen, Nginx und PostgreSQL-Client
# - build: baut den Code für das Produktions-Image (Composer, Assets)
# - prod:  Produktions-Image auf debian:trixie-slim ohne Compiler: PHP aus base kopiert, dazu Code,
#          vendor ohne Dev-Pakete und kompilierte Assets (compose.prod.yaml)
# - dev:   Entwicklung mit eingebundenem Projektordner, composer install beim ersten Start (compose.yaml)
# OPcache ist ab PHP 8.5 fest eingebaut und wird nicht extra installiert.
# Dasselbe Image startet vier Container: `app` (php-fpm, der Standardbefehl), `web` (nginx),
# `worker` und `scheduler` (jobfinder-consume). Jeder Container hat genau einen Hauptprozess,
# einen Supervisor gibt es nicht (#157). pcntl braucht der Messenger, um bei `docker compose stop`
# die laufende Message noch abzuschließen.

# rclone (mit crypt) spiegelt die Backups verschlüsselt nach Google Drive (Konzept § 4.9).
# Feste Version; das offizielle Image enthält ein statisch gebautes Binary, das wir nur kopieren.
# Beim Aktualisieren auch die CI prüfen (.github/workflows/ci.yml liest die Version hier aus).
ARG RCLONE_VERSION=1.76.0
FROM rclone/rclone:${RCLONE_VERSION} AS rclone

FROM php:8.5-fpm-trixie AS base

# PostgreSQL-Client (pg_dump, pg_restore und psql für die Backups) aus dem offiziellen PGDG-Repository,
# weil er mindestens die Version des Servers (postgres:18 in compose.yaml) haben muss;
# Debian trixie bringt nur 17 mit. /backups ist das Ziel der Backups; das Volume `backups`
# übernimmt beim ersten Start den Besitzer www-data.
#
# qpdf fügt die PDFs der Bewerbungsmappe zusammen (#217, Konzept § 4.11, vom PO am 15.12.2026 freigegeben).
# gd (nur mit PNG) braucht setasign/fpdf; die Mappe schreibt damit PNGs vor FPDF neu (#217, ADR 0010, PO am 15.12.2026).
#
# Die -dev-Pakete braucht nur das Kompilieren der Erweiterungen. Sie fliegen in derselben Schicht
# wieder raus, nur die Laufzeit-Bibliotheken der Erweiterungen bleiben (ermittelt mit ldd wie im
# offiziellen PHP-Image; Zeilen „diversion by …“ von dpkg-query nennen keine Pakete). Git steht nur
# im Dev-Image; Composer lädt im Produktions-Build Zips. Das hält das Image klein
# (PO-Entscheidung vom 11.12.2026, #131).
#
# Die Pakete der Laufzeit-Bibliotheken von PHP und allen Erweiterungen stehen danach in
# /usr/local/etc/jobfinder/laufzeit-pakete; die Stufe prod installiert genau diese (#157).
ARG POSTGRES_CLIENT_VERSION=18

RUN set -eux; \
    install -d /usr/share/postgresql-common/pgdg; \
    curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc; \
    . /etc/os-release; \
    echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        nginx unzip qpdf \
        postgresql-client-${POSTGRES_CLIENT_VERSION}; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends libicu-dev libpng-dev libpq-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" gd intl pcntl pdo_pgsql zip; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    install -d /usr/local/etc/jobfinder; \
    find /usr/local -type f \( -executable -o -name '*.so' \) -exec ldd '{}' ';' 2>/dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | awk -F: '$1 !~ /^diversion / { gsub(",", " ", $1); print $1 }' \
        | xargs -rn1 \
        | sort -u > /usr/local/etc/jobfinder/laufzeit-pakete; \
    test -s /usr/local/etc/jobfinder/laufzeit-pakete; \
    xargs -r apt-mark manual < /usr/local/etc/jobfinder/laufzeit-pakete; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -m | grep -qx gd; php -m | grep -qx intl; php -m | grep -qx pdo_pgsql; php -m | grep -qx zip; php -m | grep -qx pcntl; \
    pg_dump --version; pg_restore --version; psql --version; qpdf --version; \
    # Für die Stufe prod, die PHP von hier kopiert: der PostgreSQL-Client als Paket und die Liste
    # der geladenen Module zum Vergleich
    echo "postgresql-client-${POSTGRES_CLIENT_VERSION}" >> /usr/local/etc/jobfinder/laufzeit-pakete; \
    php -m > /usr/local/etc/jobfinder/module; \
    install -d -o www-data -g www-data /backups

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-jobfinder.ini
COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY --from=rclone /usr/local/bin/rclone /usr/local/bin/rclone

WORKDIR /app

# Standardbefehl bleibt der des PHP-Images: php-fpm im Vordergrund auf Port 9000 (Container app).
# Nginx läuft mit demselben Image als eigener Container web (compose.yaml, compose.prod.yaml).


# Baut den Code für das Produktions-Image: Abhängigkeiten ohne Dev-Pakete, optimierter
# Autoloader, aufgewärmter Cache und kompilierte Assets. Composer bleibt in dieser Stufe.
FROM base AS build

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_HOME=/tmp/composer

# Erst nur die Abhängigkeiten, damit diese Schicht bei reinen Codeänderungen aus dem Cache kommt
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
# auto-scripts: cache:clear (wärmt den Prod-Cache auf), assets:install, importmap:install. Letzteres
# lädt nichts: assets/vendor/ ist eingecheckt und kommt mit COPY ins Image (#183).
# asset-map:compile schreibt die Assets mit Versions-Hash nach public/assets.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && composer run-script --no-dev post-install-cmd \
    && bin/console asset-map:compile \
    && rm -rf var/log/*


# Produktions-Image: kein eingebundener Projektordner, kein Composer, kein composer install beim Start.
# Secrets kommen zur Laufzeit als Umgebungsvariablen (env_file in compose.prod.yaml), .env im
# Image enthält nur Platzhalter.
#
# Nicht FROM base: Das offizielle PHP-Image bringt den Compiler ($PHPIZE_DEPS) in einer eigenen
# Schicht mit (komprimiert rund 118 MB), die sich nachträglich nicht entfernen lässt. Deshalb ein
# schlankes Debian, in das PHP samt Erweiterungen, Konfiguration und rclone aus base kopiert wird
# (alles unter /usr/local), ohne Header, phpize und die Helfer zum Bauen von Erweiterungen. Die
# Laufzeit-Bibliotheken kommen als Pakete laut der Liste aus base, dazu nginx und qpdf, der PostgreSQL-Client aus
# demselben PGDG-Repository (Schlüssel und Quelle aus base). Fehlt danach eine Bibliothek oder lädt
# ein Modul nicht, bricht der Build ab: ldd über alles unter /usr/local und Vergleich von `php -m`
# mit base (#157, PO-Entscheidung vom 12.12.2026).
FROM debian:trixie-slim AS prod

LABEL org.opencontainers.image.source="https://github.com/Sproxs/jobfinder" \
      org.opencontainers.image.description="Jobfinder"

# Wie im offiziellen PHP-Image
ENV PHP_INI_DIR=/usr/local/etc/php

RUN --mount=type=bind,from=base,source=/,target=/base set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates; \
    install -d /usr/share/postgresql-common/pgdg; \
    cp /base/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc /usr/share/postgresql-common/pgdg/; \
    cp /base/etc/apt/sources.list.d/pgdg.list /etc/apt/sources.list.d/; \
    apt-get update; \
    xargs -r apt-get install -y --no-install-recommends nginx qpdf < /base/usr/local/etc/jobfinder/laufzeit-pakete; \
    rm -rf /var/lib/apt/lists/*; \
    tar -C /base/usr/local \
        --exclude=./include --exclude=./lib/php/build --exclude=./php/man \
        --exclude=./bin/phpize --exclude=./bin/php-config --exclude=./bin/docker-php-source \
        --exclude='./bin/docker-php-ext-*' \
        -cf - . | tar -C /usr/local -xf -; \
    if find /usr/local -type f \( -executable -o -name '*.so' \) -exec ldd '{}' ';' 2>/dev/null | grep 'not found'; then exit 1; fi; \
    php -m | diff /base/usr/local/etc/jobfinder/module -; \
    php-fpm --test; nginx -v; qpdf --version; \
    pg_dump --version; pg_restore --version; psql --version; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    install -d -o www-data -g www-data /backups

COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zzz-jobfinder-prod.ini

ENV APP_ENV=prod \
    APP_DEBUG=0

WORKDIR /app

# Wie im offiziellen PHP-Image: php-fpm im Vordergrund (Container app), SIGQUIT beendet es,
# nachdem laufende Anfragen fertig sind. docker/consume.sh und nginx behandeln SIGQUIT ebenso.
STOPSIGNAL SIGQUIT
EXPOSE 9000
ENTRYPOINT ["docker-php-entrypoint"]
CMD ["php-fpm"]

# Der Code gehört root; schreiben darf www-data nur in var/ (Cache, Logs, var/share).
COPY --from=build /app /app
RUN chown -R www-data:www-data /app/var

# Start der Container worker und scheduler. Hier statt in base: Eine Änderung am Skript
# macht so nur diese Schicht ungültig, nicht composer install und den Build-Cache davor.
COPY docker/consume.sh /usr/local/bin/jobfinder-consume

# Commit, aus dem das Image gebaut wurde (Statusseite). Die CI setzt ihn; als letzte Schicht,
# damit alle Schichten davor aus dem Cache kommen.
ARG JOBFINDER_COMMIT=""
ENV JOBFINDER_COMMIT=${JOBFINDER_COMMIT}


# Entwicklung: Projektordner eingebunden (compose.yaml), composer install beim ersten Start.
# Muss die letzte Stufe bleiben oder in compose.yaml als target stehen.
FROM base AS dev

# UID/GID des Host-Nutzers, damit Dateien im eingebundenen Projektordner
# dem Host-Nutzer gehören (siehe README).
ARG UID=1000
ARG GID=1000

# Git für Composer (Pakete aus der Quelle, composer require); im Produktions-Image nicht nötig
RUN apt-get update \
    && apt-get install -y --no-install-recommends git \
    && rm -rf /var/lib/apt/lists/*

RUN groupmod -o -g "${GID}" www-data \
    && usermod -o -u "${UID}" -g "${GID}" www-data \
    && chown www-data:www-data /backups

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/entrypoint.sh /usr/local/bin/jobfinder-entrypoint
# Start der Container worker und scheduler (wie in prod spät, damit Änderungen wenig Cache kosten)
COPY docker/consume.sh /usr/local/bin/jobfinder-consume

ENV COMPOSER_HOME=/tmp/composer

ENTRYPOINT ["jobfinder-entrypoint"]
CMD ["php-fpm"]
