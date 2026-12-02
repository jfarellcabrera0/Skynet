#!/bin/sh
# Boot the Skynet app for local testing: dependencies, .env, database, assets,
# then `php artisan serve`. Idempotent, so restarts are cheap.
set -eu
cd /app
git config --global --add safe.directory /app 2>/dev/null || true

echo "==> composer install"
composer install --no-interaction --no-progress --prefer-dist

if [ ! -f .env ]; then
    echo "==> creating .env from .env.example"
    cp .env.example .env
fi

if ! grep -qE '^APP_KEY=.+' .env; then
    php artisan key:generate --force
fi

echo "==> migrate"
php artisan migrate --force

# The assistant is single-tenant (User::first()); make sure that user exists.
php artisan tinker --execute="if (! App\Models\User::query()->exists()) { Artisan::call('db:seed', ['--force' => true]); echo 'seeded the owner user'.PHP_EOL; }"

if [ "${SKYNET_SKIP_ASSETS:-0}" != "1" ]; then
    echo "==> npm ci + build (Wayfinder runs artisan during the build)"
    [ -d node_modules/.bin ] || npm ci --no-audit --no-fund
    npm run build
fi

echo "==> serving on ${APP_URL:-http://localhost:8000} (chat: /chat, voice: /voice)"
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
