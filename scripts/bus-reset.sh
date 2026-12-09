#!/bin/sh
# I-039 — dev-only bus reset: drain the streams, recreate the consumers, forget inbox idempotency and unsent outbox.
#
#   make bus-reset
#
# Refuses to run outside the dev stack (APP_ENV=production) and says exactly what it removed.
set -eu

cd "$(dirname "$0")/.." || exit 1

app_env=$(sed -n 's/^APP_ENV=//p' .env 2>/dev/null || echo local)
if [ "$app_env" = "production" ]; then
    echo "bus-reset: refuses to run with APP_ENV=production" >&2
    exit 1
fi

echo "== bus-reset (dev) $(date -u +%Y-%m-%dT%H:%M:%SZ)"

echo "-- streams"
docker compose run --rm -T --entrypoint sh nats-init -c '
  for s in $(nats --server nats://nats:4222 stream ls 2>/dev/null); do
    nats --server nats://nats:4222 stream purge "$s" -f >/dev/null 2>&1 && echo "   purged $s"
  done
' || echo "   streams already empty"

echo "-- consumers"
docker compose run --rm -T nats-init 2>&1 | sed 's/^/   /'

echo "-- database"
docker compose exec -T postgres psql -U memeos -d memeos -c \
  "delete from inbox_messages; delete from outbox_messages where sent_at is null;" 2>&1 | sed 's/^/   /'

echo "-- doctor"
sh scripts/doctor.sh | tail -5
