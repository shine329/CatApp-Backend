# Production image for Railway (docs/DEPLOY_RAILWAY.md). One image, three roles:
# CONTAINER_ROLE=web (default) | worker | scheduler. Not built or run on the
# development PC (no Docker there); the first build happens on Railway.
FROM dunglas/frankenphp:1-php8.4-alpine

RUN install-php-extensions intl pdo_pgsql zip bcmath opcache pcntl gd redis

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first, so code changes don't reinstall them.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chmod +x docker/railway/start.sh

ENV APP_ENV=production \
    LOG_CHANNEL=stderr

CMD ["/app/docker/railway/start.sh"]
