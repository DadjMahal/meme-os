#!/bin/sh
# I-039 — one read-only health report for the whole dev stack.
#
#   make doctor
#
# Prints boot_id, the app-profile containers, our published port, NATS streams with per-consumer pending
# counters, outbox/DLQ depth, pending migrations and free disk. Exit 1 if anything is off, and the offending
# line says which check failed. It never writes: no migrations, no restarts, no container changes.
set -u

cd "$(dirname "$0")/.." || exit 1

BOOT_ID=$(cat /proc/sys/kernel/random/boot_id 2>/dev/null || echo unknown)
WEB_PORT=$(sed -n 's/^WEB_PORT=//p' .env 2>/dev/null)
WEB_PORT=${WEB_PORT:-1003}

bad=0
note() { printf '  %-28s %s\n' "$1" "$2"; }
fail() { bad=1; printf '  %-28s %s\n' "$1" "FAIL: $2"; }
section() { printf '\n== %s\n' "$1"; }

printf 'MEME OS doctor  (%s)\nboot_id %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$BOOT_ID"

section "containers (profile app)"
for svc in web horizon reverb bus-relay bus-consumer scheduler sim-runner postgres redis nats; do
    state=$(docker compose --profile app ps --format '{{.Service}} {{.State}}' 2>/dev/null | awk -v s="$svc" '$1==s {print $2}' | head -1)
    case "$state" in
        running) note "$svc" running ;;
        "") fail "$svc" "not created (docker compose --profile app up -d)" ;;
        *) fail "$svc" "state=$state" ;;
    esac
done

section "port"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:${WEB_PORT}/login" 2>/dev/null)
if [ "$code" = "200" ]; then note "127.0.0.1:${WEB_PORT}" "200"; else fail "127.0.0.1:${WEB_PORT}" "HTTP ${code:-none}"; fi

section "nats"
jsz=$(docker compose exec -T web curl -s --max-time 5 'http://nats:8222/jsz?streams=true&consumers=true' 2>/dev/null)
if [ -z "$jsz" ]; then
    fail "nats monitoring" "no answer on nats:8222/jsz (is the nats container up?)"
else
    printf '%s' "$jsz" | python3 scripts/doctor_bus.py || bad=1
fi

section "bus queues"
counts=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc \
    "select (select count(*) from outbox_messages where sent_at is null), (select count(*) from outbox_messages where status = 'dead'), (select count(*) from inbox_messages)" 2>/dev/null | tr -d ' ')
if [ -z "$counts" ]; then
    fail "postgres" "psql unavailable"
else
    unsent=$(printf '%s' "$counts" | cut -d'|' -f1)
    dead=$(printf '%s' "$counts" | cut -d'|' -f2)
    inbox=$(printf '%s' "$counts" | cut -d'|' -f3)
    note "outbox unsent" "$unsent"
    note "outbox dead (DLQ)" "$dead"
    note "inbox rows" "$inbox"
    [ "$dead" = "0" ] || fail "DLQ" "$dead dead message(s) — inspect before make bus-reset"
fi

section "freshness (R-212)"
# The market is generated on a virtual clock, so event time says nothing about whether the feed is alive.
# What says it is the ingestor's own heartbeat, and the newest row it stored.
ing_age=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc \
    "select coalesce(min(extract(epoch from (now() - received_at)))::int, -1) from service_heartbeats where service = 'ingestor'" 2>/dev/null | tr -d ' ')
case "${ing_age:-x}" in
    -1) fail "ingestor heartbeat" "no heartbeat row for the ingestor" ;;
    ''|*[!0-9-]*) fail "ingestor heartbeat" "cannot read the heartbeat" ;;
    *) if [ "$ing_age" -le 60 ]; then note "ingestor heartbeat" "${ing_age}s ago"; else fail "ingestor heartbeat" "last heartbeat ${ing_age}s ago (> 60 s) - the feed stopped" ; fi ;;
esac

events=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc "select count(*) from market_events" 2>/dev/null | tr -d ' ')
note "market events stored" "${events:-unknown}"

stale_hb=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc \
    "select count(*) from service_heartbeats where now() - received_at > interval '120 seconds'" 2>/dev/null | tr -d ' ')
if [ "${stale_hb:-x}" = "0" ]; then note "stale heartbeats" "0"; else fail "heartbeats" "${stale_hb:-unknown} service row(s) silent for more than 120 s"; fi

section "migrations"
pending=$(docker compose exec -T web php artisan migrate:status --no-ansi 2>/dev/null | grep -c 'Pending')
if [ "${pending:-1}" = "0" ]; then note "pending migrations" "0"; else fail "pending migrations" "${pending:-unknown}"; fi

section "disk"
free=$(df -Pk . | awk 'NR==2 {printf "%d", $4/1024}')
if [ "${free:-0}" -ge 2048 ]; then note "free in project volume" "${free} MB"; else fail "free" "${free} MB"; fi

printf '\n'
if [ "$bad" -eq 0 ]; then
    echo "RESULT: OK (nothing to fix)"
    exit 0
fi
echo "RESULT: PROBLEMS FOUND (see FAIL lines above)"
exit 1
