#!/bin/sh
set -e
cd /app

if [ -z "$APP_KEY" ]; then
  echo "APP_KEY is empty. Run ./install.sh, or set APP_KEY in .env (php artisan key:generate --show)." >&2
  exit 1
fi

# Only the web container runs migrations; it retries while Postgres starts.
if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
  i=0
  until php artisan migrate --force --no-interaction; do
    i=$((i + 1))
    if [ "$i" -ge 30 ]; then echo "Database never became ready" >&2; exit 1; fi
    echo "Waiting for the database..."
    sleep 2
  done
fi

php artisan config:cache >/dev/null
php artisan view:cache >/dev/null

exec "$@"
