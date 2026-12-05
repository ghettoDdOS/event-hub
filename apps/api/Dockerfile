FROM composer:2.10.3 AS composer

FROM php:8.5.12-fpm-bookworm AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libpq-dev librabbitmq-dev libzip-dev unzip git \
    && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql pcntl zip \
    && pecl install amqp-2.2.0 \
    && docker-php-ext-enable amqp \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/eventhub.ini
WORKDIR /app
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install mbstring \
    && rm -rf /var/lib/apt/lists/*

FROM runtime AS development

FROM runtime AS production
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader \
    && composer check-platform-reqs --no-dev
COPY bin bin
COPY config config
COPY migrations migrations
COPY public public
COPY src src
RUN mkdir -p var technical-logs unleash-cache participant-csv \
    && chown -R www-data:www-data var technical-logs unleash-cache participant-csv \
    && chmod 0700 technical-logs unleash-cache participant-csv
ENV APP_RUNTIME_OPTIONS='{"disable_dotenv":true}'
USER www-data
