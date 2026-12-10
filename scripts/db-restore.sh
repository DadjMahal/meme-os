#!/bin/sh
# I-036 — restore a dump written by scripts/db-backup.sh: `make db-restore FILE=data/backups/....dump`.
#
# This DROPS the public schema and replays the archive. It is one of only two destructive database commands
# in the repo (the other is `make demo-reset`), and it refuses to run without an explicit FILE= argument.
#
# Proof it worked is read back out of the database, not asserted: table count before/after, and the
# result_hash of a saved simulation run. A hash produced by a real deterministic replay is the one thing a
# half-finished restore cannot fake.
set -eu

cd "$(dirname "$0")/.." || exit 1

FILE=${1:-}
if [ -z "$FILE" ]; then
    printf 'usage: make db-restore FILE=data/backups/memeos-YYYY-MM-DDTHH-MM-SSZ.dump\n' >&2
    exit 2
fi
if [ ! -f "$FILE" ]; then
    printf 'no such dump: %s\n' "$FILE" >&2
    exit 2
fi

PSQL="docker compose exec -T postgres psql -U memeos -d memeos"

# A file pg_restore cannot list is not a dump; refuse before touching the live schema.
docker compose exec -T postgres pg_restore --list < "$FILE" > /dev/null \
    || { echo "this file is not a readable pg_dump archive - nothing was changed" >&2; exit 1; }

BEFORE=$($PSQL -tAc "select count(*) from information_schema.tables where table_schema='public';" | tr -d '\r ')
HASH_BEFORE=$($PSQL -tAc "select coalesce(result_hash,'') from simulation_runs where result_hash is not null order by started_at desc limit 1;" 2>/dev/null | tr -d '\r ' || true)
RUNS_BEFORE=$($PSQL -tAc "select count(*) from simulation_runs;" 2>/dev/null | tr -d '\r ' || echo '?')
AUDIT_BEFORE=$($PSQL -tAc "select count(*) from audit_events;" 2>/dev/null | tr -d '\r ' || echo '?')

printf 'restore  %s\n' "$FILE"
printf 'before   %s public tables, %s simulation_runs, %s audit_events\n' "${BEFORE:-?}" "${RUNS_BEFORE:-?}" "${AUDIT_BEFORE:-?}"

printf 'dropping the public schema...\n'
# The extension lives outside `public`, so it survives the drop. The schema itself is NOT recreated here:
# the archive carries its own `CREATE SCHEMA public`, and pre-creating it makes pg_restore stop with
# "schema public already exists" before it has restored a single table.
$PSQL -v ON_ERROR_STOP=1 -c 'drop schema public cascade;' > /dev/null \
    || { echo "could not drop the public schema" >&2; exit 1; }

printf 'replaying the dump...\n'
docker compose exec -T postgres pg_restore -U memeos -d memeos --no-owner --no-privileges --exit-on-error < "$FILE" \
    || { echo "pg_restore failed - the database is NOT in a good state; restore again from a known dump" >&2; exit 1; }

# Recreating the schema by hand is only needed for a dump that does not carry one; after a successful
# restore it always exists, so this is a guard against the "no schema at all" case rather than the normal path.
$PSQL -tAc "select 1 from information_schema.schemata where schema_name='public';" | grep -q 1 \
    || $PSQL -v ON_ERROR_STOP=1 -c 'create schema public;' > /dev/null

AFTER=$($PSQL -tAc "select count(*) from information_schema.tables where table_schema='public';" | tr -d '\r ')
HASH_AFTER=$($PSQL -tAc "select coalesce(result_hash,'') from simulation_runs where result_hash is not null order by started_at desc limit 1;" 2>/dev/null | tr -d '\r ' || true)
RUNS_AFTER=$($PSQL -tAc "select count(*) from simulation_runs;" 2>/dev/null | tr -d '\r ' || echo '?')
AUDIT_AFTER=$($PSQL -tAc "select count(*) from audit_events;" 2>/dev/null | tr -d '\r ' || echo '?')

printf 'after    %s public tables, %s simulation_runs, %s audit_events\n' "$AFTER" "$RUNS_AFTER" "$AUDIT_AFTER"
printf 'hash     %s\n' "${HASH_AFTER:-none}"

rc=0
[ "$BEFORE" = "$AFTER" ] || { printf 'MISMATCH: table count %s -> %s\n' "$BEFORE" "$AFTER" >&2; rc=1; }
[ "$RUNS_BEFORE" = "$RUNS_AFTER" ] || { printf 'MISMATCH: simulation_runs %s -> %s\n' "$RUNS_BEFORE" "$RUNS_AFTER" >&2; rc=1; }
[ "$AUDIT_BEFORE" = "$AUDIT_AFTER" ] || { printf 'MISMATCH: audit_events %s -> %s\n' "$AUDIT_BEFORE" "$AUDIT_AFTER" >&2; rc=1; }
if [ -n "$HASH_BEFORE" ] && [ "$HASH_BEFORE" != "$HASH_AFTER" ]; then
    printf 'MISMATCH: result_hash %s -> %s\n' "$HASH_BEFORE" "$HASH_AFTER" >&2
    rc=1
fi
[ "$rc" = "0" ] || exit 1

# A dropped-and-recreated schema invalidates every cached relation OID held by a long-lived client. The queue
# workers (Horizon), the bus consumer and the scheduler are exactly that: they keep a connection open, and
# after this restore any of their queries can fail with `could not open relation with OID <n>`. Restarting them
# is part of the restore, not a troubleshooting step.
printf '\nrestarting the workers that hold cached relation OIDs...\n'
docker compose restart horizon scheduler bus-consumer bus-relay pulse-rollup store-writer > /dev/null 2>&1 \
    && printf 'restarted horizon, scheduler, bus-consumer, bus-relay, pulse-rollup, store-writer\n' \
    || printf 'WARNING: could not restart the workers; restart them by hand before using the app\n'

printf '\033[32mRESTORE OK\033[0m — same table count, same row counts, same sample result_hash\n'
