#!/bin/sh
# I-036 — one command for a local PostgreSQL dump: `make db-backup`.
#
# The dump lands OUTSIDE git in data/backups/, is a custom-format archive written by pg_dump inside the
# postgres container (so no host client version has to match) and is proven readable by pg_restore before
# this script claims it worked.
#
# Only the `public` schema is dumped, on purpose. The database runs on TimescaleDB, but ADR-0003 says no
# hypertables are created until there is measured need — the `_timescaledb_catalog`/`_timescaledb_internal`
# schemas hold that extension's own bookkeeping, and dumping them makes a restore fail with duplicate keys
# in the extension's metadata table. The extension itself is recreated by db-restore.sh.
set -eu

cd "$(dirname "$0")/.." || exit 1

DIR=${MEMEOS_BACKUP_DIR:-data/backups}
mkdir -p "$DIR"

STAMP=$(date -u +%Y-%m-%dT%H-%M-%SZ)
OUT="$DIR/memeos-$STAMP.dump"

if [ -e "$OUT" ]; then
    echo "refusing to overwrite $OUT" >&2
    exit 1
fi

docker compose exec -T postgres pg_dump -U memeos -d memeos \
    --schema=public --format=custom --no-owner --no-privileges --no-acl \
    > "$OUT" || { rm -f "$OUT"; echo "pg_dump failed" >&2; exit 1; }

SIZE=$(wc -c < "$OUT" | tr -d ' ')
if [ "$SIZE" -lt 1000 ]; then
    echo "dump is suspiciously small ($SIZE bytes) - refusing to keep it" >&2
    rm -f "$OUT"
    exit 1
fi

# A dump that cannot be listed is not a backup: prove it is readable before saying it worked.
docker compose exec -T postgres pg_restore --list < "$OUT" > /dev/null \
    || { echo "pg_restore cannot read this dump - refusing to keep it" >&2; rm -f "$OUT"; exit 1; }

TABLES=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc \
    "select count(*) from information_schema.tables where table_schema='public';" | tr -d '\r ')
ROWS=$(docker compose exec -T postgres psql -U memeos -d memeos -tAc \
    "select coalesce(sum(n_live_tup),0) from pg_stat_user_tables;" | tr -d '\r ')

printf 'backup   %s\n' "$OUT"
printf 'size     %s bytes\n' "$SIZE"
printf 'tables   %s public tables, about %s live rows\n' "$TABLES" "$ROWS"
printf 'restore  make db-restore FILE=%s\n' "$OUT"
