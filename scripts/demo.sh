#!/usr/bin/env bash
# I-035 — a clean clone to a working demo, one command: `make demo`.
#
# It is deliberately boring: create the two .env files from their examples (never from the existing ones),
# build assets if the manifest is missing, bring the app profile up, wait for the database, migrate, seed the
# demo accounts and the reference data, create the JetStream topology, then prove the site answers with HTTP 200
# before it prints anything. If a step fails, the script stops and says which step.
#
# Env it respects: WEB_PORT (else from .env, else 1003), MEMEOS_DEMO_PASSWORD (default memeos-demo-only),
# DEMO_KEEP_DATA=1 (skip `db:seed --force` re-run; migrations always run), DEMO_TIMEOUT (default 180).
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

TIMEOUT=${DEMO_TIMEOUT:-180}
RESET=0
for arg in "$@"; do
    case "$arg" in
        --reset) RESET=1 ;;
    esac
done

step=0
say() { step=$((step + 1)); printf '\n\033[1m== %d. %s\033[0m\n' "$step" "$1"; }
ok() { printf '   ok  %s\n' "$1"; }
die() { printf '\n\033[31mDEMO FAILED: %s\033[0m\n' "$1" >&2; exit 1; }

UID_GID="$(id -u):$(id -g)"

say "environment files"
# A .env that exists is never overwritten: it may hold the owner's own choices. The root .env drives compose,
# apps/web/.env is what Laravel reads (see the NOTE in docker-compose.yml about not using env_file).
if [ ! -f .env ]; then
    cp .env.example .env || die "could not create .env"
    ok ".env created from .env.example"
else
    ok ".env already present (left alone)"
fi
if [ ! -f apps/web/.env ]; then
    cp apps/web/.env.example apps/web/.env || die "could not create apps/web/.env"
    ok "apps/web/.env created from apps/web/.env.example"
else
    ok "apps/web/.env already present (left alone)"
fi
WEB_PORT=$(sed -n 's/^WEB_PORT=//p' .env 2>/dev/null)
WEB_PORT=${WEB_PORT:-1003}
ok "app will be on http://127.0.0.1:${WEB_PORT}"

say "tool images and dependencies"
# PHP dependencies FIRST. The Vite build imports `../../vendor/tightenco/ziggy` from resources/js/app.ts, so
# building before `composer install` fails with "Could not resolve" on a clean clone. This order is the whole
# point of the fresh-clone test: it caught exactly this.
if [ ! -d apps/web/vendor ]; then
    docker compose run --rm --user "$UID_GID" web-tools composer install --no-interaction --prefer-dist \
        || die "composer install (web-tools) - see the output above"
    ok "vendor/ installed"
else
    ok "vendor/ already present"
fi
if [ ! -f apps/web/public/build/manifest.json ]; then
    docker compose run --rm node-tools sh -c 'npm ci --silent && npm run build' \
        || die "asset build (node-tools) - see the output above"
    ok "public/build/manifest.json built"
else
    ok "public/build/manifest.json already present"
fi
rm -f apps/web/public/hot 2>/dev/null || true

say "application key"
# A fresh clone has APP_KEY= in .env.example, so every request dies with MissingAppKeyException (HTTP 500).
# Generating the key here is part of "a clean clone to a working demo", not something the owner should discover.
if ! grep -qE '^APP_KEY=base64:.+' apps/web/.env 2>/dev/null; then
    docker compose run --rm --user "$UID_GID" web-tools php artisan key:generate --force \
        || die "php artisan key:generate"
    ok "APP_KEY generated"
else
    ok "APP_KEY already set (left alone)"
fi

say "infrastructure (postgres, redis, nats)"
docker compose up -d postgres redis nats || die "docker compose up (infra)"

deadline=$(( $(date +%s) + TIMEOUT ))
printf '   waiting for postgres to answer'
until docker compose exec -T postgres pg_isready -U memeos -d memeos >/dev/null 2>&1; do
    if [ "$(date +%s)" -ge "$deadline" ]; then
        printf '\n'
        die "postgres did not become ready within ${TIMEOUT}s (docker compose logs postgres)"
    fi
    printf '.'
    sleep 2
done
printf '\n'
ok "postgres is ready"

say "database schema"
if [ "$RESET" -eq 1 ]; then
    docker compose run --rm --user "$UID_GID" web-tools php artisan migrate:fresh --force \
        || die "migrate:fresh"
    ok "database dropped and recreated (make demo-reset)"
else
    docker compose run --rm --user "$UID_GID" web-tools php artisan migrate --force \
        || die "migrate"
    ok "migrations are up to date"
fi

say "demo data"
# The seeder refuses to run outside local/testing, so this cannot leak into a real environment.
if [ "${DEMO_KEEP_DATA:-0}" = "1" ]; then
    ok "DEMO_KEEP_DATA=1 - seeders skipped"
else
    docker compose run --rm --user "$UID_GID" web-tools php artisan db:seed --force \
        || die "db:seed"
    ok "demo accounts, AI catalog, projects and reference data seeded"
fi

say "bus topology (JetStream streams and consumers)"
docker compose --profile app run --rm nats-init || die "nats-init (scripts/nats-init.sh)"
ok "streams and durable consumers exist"

say "the application (profile app)"
docker compose --profile app up -d || die "docker compose up (app)"
ok "web, horizon, reverb, bus-relay, bus-consumer, scheduler, sim-runner, research-worker started"

say "does it answer?"
deadline=$(( $(date +%s) + TIMEOUT ))
code=""
printf '   waiting for http://127.0.0.1:%s/login' "$WEB_PORT"
while :; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:${WEB_PORT}/login" 2>/dev/null)
    [ "$code" = "200" ] && break
    if [ "$(date +%s)" -ge "$deadline" ]; then
        printf '\n'
        die "the app did not answer 200 within ${TIMEOUT}s (last code: ${code:-none}; docker compose logs web)"
    fi
    printf '.'
    sleep 2
done
printf '\n'
ok "GET /login -> 200"

say "what to do next"
cat <<EOF

  Open:      http://127.0.0.1:${WEB_PORT}/os
  Accounts:  analyst@memeos.local / ${MEMEOS_DEMO_PASSWORD:-memeos-demo-only}
             (viewer, analyst, strategy_editor, operator, administrator @memeos.local - same password)
  Stop:      make down
  Health:    make doctor
  Reset:     make demo-reset   (deletes the local database)

  Full one-page guide: docs/OWNER-QUICKSTART.md

EOF

printf '\033[32mDEMO READY\033[0m\n'
