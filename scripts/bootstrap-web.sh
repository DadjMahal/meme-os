#!/usr/bin/env bash
# Task W-001. Generates the Laravel framework files into apps/web WITHOUT overwriting the domain overlay.
# DRAFT: written without the ability to run it. The assistant must run it, fix what breaks and
# record the exact resolved versions in docs/tasks/HANDOFF.md.
#
# Base = the official Laravel Vue starter kit (Inertia + Vue 3 + TypeScript + auth screens), so that
# login, layouts and the Vite/TS toolchain are NOT hand-written. If the package name or its layout
# changed by the time you run this, adapt the script, keep the principle (overlay wins) and log it.
set -euo pipefail
cd "$(dirname "$0")/.."

if [ -f apps/web/artisan ]; then
  echo "apps/web already bootstrapped (artisan exists) - nothing to do"; exit 0
fi

docker compose run --rm --no-deps web-tools bash -euo pipefail -c '
  rm -rf /tmp/laravel
  composer create-project laravel/vue-starter-kit /tmp/laravel --prefer-dist --no-interaction
  # -n = never overwrite: the overlay (our domain code, migrations, config/memeos.php, resources/js/memeos) wins.
  cp -rn /tmp/laravel/. /app/
  cd /app
  composer require laravel/sanctum laravel/horizon laravel/reverb --no-interaction
  php artisan key:generate
'

cat <<'EOF'

Laravel + Vue starter kit generated. Manual steps left for W-001 / F-001 (see docs/tasks/SPRINT-01.md and BACKLOG.md):
  1. bootstrap/providers.php  -> add App\Providers\MemeOsServiceProvider::class
  2. bootstrap/app.php        -> Sanctum stateful API middleware (first-party SPA calls /api/v1 with the session cookie)
  3. .env                     -> DB_CONNECTION=pgsql (values from /.env.example), REDIS_HOST=redis, QUEUE_CONNECTION=redis
  4. phpunit.xml              -> tests run against PostgreSQL (database memeos_test), NOT sqlite
  5. php artisan migrate && php artisan test
  6. resources/js/pages       -> the kit may use `pages/` or `Pages/`; move our pages/memeos/* to match its Inertia resolver
EOF
