FROM php:8.3-fpm-alpine

RUN apk add --no-cache postgresql-dev libzip-dev icu-dev freetype-dev libjpeg-turbo-dev libpng-dev $PHPIZE_DEPS \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql bcmath zip intl gd opcache \
 && pecl install redis && docker-php-ext-enable redis \
 && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative \
 && rm -f .env .env.testing \
 && chown -R www-data:www-data storage bootstrap/cache

RUN { echo 'opcache.enable=1'; echo 'opcache.validate_timestamps=0'; echo 'opcache.memory_consumption=192'; echo 'expose_php=Off'; echo 'memory_limit=256M'; echo 'upload_max_filesize=6M'; echo 'post_max_size=8M'; } > /usr/local/etc/php/conf.d/prod.ini

USER www-data
CMD ["sh", "-c", "php artisan config:cache && php artisan route:cache && php artisan view:cache && php-fpm"]
