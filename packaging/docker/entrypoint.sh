#!/usr/bin/env bash
set -euo pipefail

mkdir -p /data/database
mkdir -p /app/storage/app/public \
         /app/storage/framework/cache/data \
         /app/storage/framework/sessions \
         /app/storage/framework/testing \
         /app/storage/framework/views \
         /app/storage/logs

DB_FILE="${DB_DATABASE:-/data/database/database.sqlite}"
if [ ! -f "$DB_FILE" ]; then
    touch "$DB_FILE"
fi

# Only the web container runs migrations and config caching so the queue worker does not race on SQLite.
if [ "${PAPYRUS_ROLE:-web}" = "web" ]; then
    php artisan migrate --force --no-interaction
    php artisan storage:link --force --no-interaction || true
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

exec "$@"
