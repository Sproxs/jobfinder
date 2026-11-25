# App-Container: PHP-FPM und Nginx, gestartet von Supervisor.
# OPcache ist ab PHP 8.5 fest eingebaut und wird nicht extra installiert.
# Dasselbe Image startet auch die Container `worker` und `scheduler` (jobfinder-consume);
# pcntl braucht der Messenger, um bei `docker compose stop` die laufende Message noch abzuschließen.
FROM php:8.5-fpm-trixie

# UID/GID des Host-Nutzers, damit Dateien im eingebundenen Projektordner
# dem Host-Nutzer gehören (siehe README).
ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        nginx supervisor git unzip \
        libicu-dev libpq-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" intl pcntl pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* \
    && groupmod -o -g "${GID}" www-data \
    && usermod -o -u "${UID}" -g "${GID}" www-data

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
