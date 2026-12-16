#!/bin/sh
# Railway entrypoint. CONTAINER_ROLE picks what this container runs.
set -e

php artisan config:cache
php artisan route:cache
php artisan event:cache

case "${CONTAINER_ROLE:-web}" in
  web)
    # Runs on every deploy, before traffic switches; --isolated takes a lock so
    # two starting containers never migrate at once.
    php artisan migrate --force --isolated
    # Roles always; catalogue and content only into empty tables (never overwrites staff edits).
    php artisan catapp:seed-reference --no-interaction
    exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"
    ;;
  worker)
    exec php artisan queue:work --tries=3 --max-time=3600
    ;;
  scheduler)
    exec php artisan schedule:work
    ;;
  *)
    echo "Unknown CONTAINER_ROLE: ${CONTAINER_ROLE}" >&2
    exit 1
    ;;
esac
