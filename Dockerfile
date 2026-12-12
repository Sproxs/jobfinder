# Ein Dockerfile, drei Stufen (dazu rclone, siehe unten):
# - base:  PHP-FPM und Nginx, gestartet von Supervisor, samt Erweiterungen und PostgreSQL-Client
# - prod:  Produktions-Image mit Code, vendor ohne Dev-Pakete und kompilierten Assets (compose.prod.yaml)
# - dev:   Entwicklung mit eingebundenem Projektordner, composer install beim ersten Start (compose.yaml)
# OPcache ist ab PHP 8.5 fest eingebaut und wird nicht extra installiert.
# Dasselbe Image startet auch die Container `worker` und `scheduler` (jobfinder-consume);
# pcntl braucht der Messenger, um bei `docker compose stop` die laufende Message noch abzuschließen.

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
# Die -dev-Pakete braucht nur das Kompilieren der Erweiterungen. Sie fliegen in derselben Schicht
# wieder raus, nur die Laufzeit-Bibliotheken der Erweiterungen bleiben (ermittelt mit ldd wie im
# offiziellen PHP-Image; Zeilen „diversion by …“ von dpkg-query nennen keine Pakete). Git steht nur
# im Dev-Image; Composer lädt im Produktions-Build Zips. Das hält das Image klein
# (PO-Entscheidung vom 11.12.2026, #131).
ARG POSTGRES_CLIENT_VERSION=18

RUN set -eux; \
    install -d /usr/share/postgresql-common/pgdg; \
    curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc; \
    . /etc/os-release; \
    echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        nginx supervisor unzip \
        postgresql-client-${POSTGRES_CLIENT_VERSION}; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends libicu-dev libpq-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" intl pcntl pdo_pgsql zip; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local -type f \( -executable -o -name '*.so' \) -exec ldd '{}' ';' 2>/dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | awk -F: '$1 !~ /^diversion / { gsub(",", " ", $1); print $1 }' \
        | xargs -rn1 \
        | sort -u \
        | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -m | grep -qx intl; php -m | grep -qx pdo_pgsql; php -m | grep -qx zip; php -m | grep -qx pcntl; \
    pg_dump --version; pg_restore --version; psql --version; \
    install -d -o www-data -g www-data /backups

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-jobfinder.ini
COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/supervisor/supervisord.conf /etc/supervisor/conf.d/jobfinder.conf
COPY --from=rclone /usr/local/bin/rclone /usr/local/bin/rclone

WORKDIR /app

EXPOSE 80

CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]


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
# auto-scripts: cache:clear (wärmt den Prod-Cache auf), assets:install, importmap:install.
# asset-map:compile schreibt die Assets mit Versions-Hash nach public/assets.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && composer run-script --no-dev post-install-cmd \
    && bin/console asset-map:compile \
    && rm -rf var/log/*


# Produktions-Image: kein eingebundener Projektordner, kein Composer, kein composer install beim Start.
# Secrets kommen zur Laufzeit als Umgebungsvariablen (env_file in compose.prod.yaml), .env im
# Image enthält nur Platzhalter.
FROM base AS prod

LABEL org.opencontainers.image.source="https://github.com/Sproxs/jobfinder" \
      org.opencontainers.image.description="Jobfinder"

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zzz-jobfinder-prod.ini

ENV APP_ENV=prod \
    APP_DEBUG=0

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
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
