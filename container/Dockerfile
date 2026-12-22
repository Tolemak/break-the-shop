FROM node:26-alpine AS web
WORKDIR /web
COPY web/package.json web/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY web/ ./
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --ignore-platform-req=ext-sockets
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative

FROM php:8.4-apache
LABEL org.opencontainers.image.source=https://github.com/Tolemak/break-the-shop
RUN docker-php-ext-install sockets pcntl opcache
COPY container/apache.conf /etc/apache2/sites-available/000-default.conf
WORKDIR /app
COPY --from=vendor /app/bin ./bin
COPY --from=vendor /app/config ./config
COPY --from=vendor /app/src ./src
COPY --from=vendor /app/vendor ./vendor
COPY --from=vendor /app/composer.json ./composer.json
COPY --from=vendor /app/public ./public
COPY --from=web /web/dist/ ./public/
ENV APP_ENV=prod APP_DEBUG=0 DATA_DIR=/data
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && php bin/console cache:warmup \
    && mkdir -p /data \
    && chown -R www-data:www-data var /data /run/apache2
USER www-data
EXPOSE 8080
VOLUME /data
