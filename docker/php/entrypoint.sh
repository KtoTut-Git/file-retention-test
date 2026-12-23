#!/bin/sh
set -e

# Only the "app" container bootstraps the project; scheduler/consumer start after it is healthy.
if [ "$CONTAINER_ROLE" = "app" ]; then
    [ -f .env ] || cp .env.example .env
    composer install --no-interaction --prefer-dist
    grep -q '^APP_KEY=base64:' .env || php artisan key:generate --force
    php artisan migrate --force
fi

exec "$@"
