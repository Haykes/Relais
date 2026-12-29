FROM php:8.4-apache-bookworm AS runtime
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev \
    librdkafka-dev unzip git \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j4 gd intl zip pcntl pdo_pgsql \
    && pecl install rdkafka-6.0.5 && docker-php-ext-enable rdkafka \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY docker/php.ini /usr/local/etc/php/conf.d/relais.ini
COPY docker/site.conf /etc/apache2/sites-available/000-default.conf
ENV COMPOSER_ALLOW_SUPERUSER=1
FROM runtime AS app
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts
COPY . .
COPY examples/catalogue.xlsx examples/catalogue.csv /app/public/examples/
RUN mkdir -p /app/var/beforeack /app/var/erp && chown -R www-data:www-data /app/var
CMD ["apache2-foreground"]
