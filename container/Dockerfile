FROM node:26-trixie-slim@sha256:a74d637856659a6f5bb7e8e815a0c9c0be1901711ae0d0279c1e8a53e8d0c27e AS web
WORKDIR /web
COPY web/package.json web/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY web/ ./
RUN npm run build

FROM composer:2.11@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer

FROM php:8.6-apache-trixie@sha256:2d32fba858407e43fb6693f2c90054dede2f4277c74380910c4482f4091491ac AS runtime
RUN docker-php-ext-install sockets pcntl

FROM runtime AS vendor
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative

FROM runtime
LABEL org.opencontainers.image.source=https://github.com/Tolemak/break-the-shop
COPY container/apache.conf /etc/apache2/sites-available/000-default.conf
WORKDIR /app
COPY --from=vendor /app/bin ./bin
COPY --from=vendor /app/config ./config
COPY --from=vendor /app/src ./src
COPY --from=vendor /app/vendor ./vendor
COPY --from=vendor /app/composer.json ./composer.json
COPY --from=vendor /app/public ./public
COPY --from=web /web/dist/ ./public/
ENV APP_ENV=prod APP_DEBUG=0 DATA_DIR=/data WEB_START_FILE=/tmp/web.started
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && php bin/console cache:warmup \
    && mkdir -p /data \
    && chown -R www-data:www-data var /data /run/apache2
USER www-data
EXPOSE 8080
VOLUME /data
CMD ["sh", "-c", "touch \"$WEB_START_FILE\" && exec apache2-foreground"]
