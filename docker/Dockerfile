# syntax=docker/dockerfile:1
FROM php:8.5-fpm-alpine

ENV COMPOSER_ALLOW_SUPERUSER=1

# Runtime extensions: PostgreSQL, intl, zip, mbstring, opcache, bcmath, pcntl (queue worker signals).
# php:8.5 already bundles OPcache; only install the extra runtime extensions.
RUN for i in 1 2 3 4 5; do apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS icu-dev libzip-dev libpq-dev oniguruma-dev linux-headers \
    && break; [ "$i" = "5" ] && exit 1; sleep 3; done \
    && for i in 1 2 3 4 5; do apk add --no-cache icu-libs icu-data-full libzip libpq oniguruma \
    && break; [ "$i" = "5" ] && exit 1; sleep 3; done \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip mbstring bcmath pcntl \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
# composer.lock is committed for reproducible builds; resolve dependencies at build time.
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts

COPY . .

# Package discovery runs after the application source is present; scripts are deferred so artisan exists.
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover --ansi

COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
COPY docker/worker/entrypoint.sh /usr/local/bin/worker-entrypoint
COPY docker/scheduler/entrypoint.sh /usr/local/bin/scheduler-entrypoint

RUN addgroup -g 1000 -S app \
    && adduser -u 1000 -S -G app app \
    && mkdir -p \
        storage/app/attachments \
        storage/app/private \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R app:app storage bootstrap/cache \
    && chmod +x /usr/local/bin/app-entrypoint /usr/local/bin/worker-entrypoint /usr/local/bin/scheduler-entrypoint

USER app

EXPOSE 9000
VOLUME ["/var/www/html/storage/app/attachments"]

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
