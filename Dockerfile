# App-Container: PHP-FPM und Nginx, gestartet von Supervisor.
# OPcache ist ab PHP 8.5 fest eingebaut und wird nicht extra installiert.
# Dasselbe Image startet auch die Container `worker` und `scheduler` (jobfinder-consume);
# pcntl braucht der Messenger, um bei `docker compose stop` die laufende Message noch abzuschließen.
FROM php:8.5-fpm-trixie

# UID/GID des Host-Nutzers, damit Dateien im eingebundenen Projektordner
# dem Host-Nutzer gehören (siehe README).
ARG UID=1000
ARG GID=1000

# PostgreSQL-Client (pg_dump/pg_restore für die Backups) aus dem offiziellen PGDG-Repository,
# weil er mindestens die Version des Servers (postgres:18 in compose.yaml) haben muss;
# Debian trixie bringt nur 17 mit. /backups ist das Ziel der Backups; das Volume `backups`
# übernimmt beim ersten Start den Besitzer www-data.
ARG POSTGRES_CLIENT_VERSION=18

RUN install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && . /etc/os-release \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        nginx supervisor git unzip \
        libicu-dev libpq-dev libzip-dev \
        postgresql-client-${POSTGRES_CLIENT_VERSION} \
    && docker-php-ext-install -j"$(nproc)" intl pcntl pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* \
    && groupmod -o -g "${GID}" www-data \
    && usermod -o -u "${UID}" -g "${GID}" www-data \
    && install -d -o www-data -g www-data /backups

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-jobfinder.ini
COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/supervisor/supervisord.conf /etc/supervisor/conf.d/jobfinder.conf
COPY docker/entrypoint.sh /usr/local/bin/jobfinder-entrypoint
COPY docker/consume.sh /usr/local/bin/jobfinder-consume

ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app

EXPOSE 80

ENTRYPOINT ["jobfinder-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
