FROM php:8.4-cli-bookworm
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /tools
RUN apt-get update && apt-get install -y --no-install-recommends unzip git libicu-dev libzip-dev \
    && docker-php-ext-install -j4 intl zip && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-plugins --no-scripts --no-interaction --no-progress
WORKDIR /project
ENTRYPOINT ["/tools/vendor/bin/phpcodearcheology"]
