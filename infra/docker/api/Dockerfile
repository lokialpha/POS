FROM php:8.5.13-cli-bookworm AS php-base

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        curl \
        libpq-dev \
        unzip \
        ${PHPIZE_DEPS} \
    && docker-php-ext-install pdo_pgsql \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && php -r "exit(extension_loaded('sodium') && extension_loaded('pdo_pgsql') && extension_loaded('redis') ? 0 : 1);" \
    && apt-get purge -y --auto-remove ${PHPIZE_DEPS} \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

FROM php-base AS runtime-build

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /src

COPY api/ /src/

RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts \
    && composer dump-autoload --optimize --no-dev --no-scripts \
    && rm -f bootstrap/cache/packages.php bootstrap/cache/services.php .env \
    && APP_ENV=local APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
        php artisan package:discover --no-interaction \
    && rm -f /usr/bin/composer

FROM php-base AS runtime

WORKDIR /var/www/html

COPY --from=runtime-build /src /var/www/html

RUN mkdir -p \
        storage/app \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R root:root /var/www/html \
    && chmod -R a-w /var/www/html \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R u+rwX,g+rwX storage bootstrap/cache

USER www-data

EXPOSE 8000

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/index.php"]

FROM php-base AS dev

RUN apt-get update \
    && apt-get install -y --no-install-recommends git \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY api/ /var/www/html/

RUN composer install --no-interaction --prefer-dist --no-scripts \
    && composer dump-autoload --no-scripts \
    && rm -f .env \
    && mkdir -p \
        storage/app \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER root

EXPOSE 8000

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/index.php"]
