FROM php:8.4-fpm-alpine

# Runtime libraries stay; build tools ($PHPIZE_DEPS) are removed at the end.
RUN apk add --no-cache icu-dev libzip-dev postgresql-dev oniguruma-dev linux-headers \
        libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install intl pdo_pgsql zip bcmath mbstring opcache pcntl gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
