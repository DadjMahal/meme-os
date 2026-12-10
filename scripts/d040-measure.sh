#!/bin/bash
# D-040 — measurements for ADR-0003 ("Postgres first, no hypertables until measured").
#
# Loads a deterministic synthetic history at the cadence the demo scenario actually produces
# (2 914 events per virtual hour), measures table sizes and the p95 of the four market endpoints,
# takes EXPLAIN ANALYZE of their queries, then removes the measurement rows and puts the demo feed
# back exactly as it was.
#
#   bash scripts/d040-measure.sh [events_per_hour]
#
# Output: reports/sprint-03/D-040.raw.txt
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

RATE="${1:-2914}"
OUT=reports/sprint-03/D-040.raw.txt
TAG='synthetic:d040:1'
BACKUP=market_events_d040_backup
: > "$OUT"

say() { echo "$*" | tee -a "$OUT"; }
psql_() { docker compose exec -T postgres psql -U memeos -d memeos -v ON_ERROR_STOP=1 "$@"; }

exists=$(psql_ -tAc "select to_regclass('public.$BACKUP') is not null" | tr -d ' \r')
if [ "$exists" = "t" ]; then
    say "refusing to start: $BACKUP already exists — a previous run stopped before restoring"
    exit 1
fi

say "D-040 measurement — boot_id $(cat /proc/sys/kernel/random/boot_id)"
say "rate: ${RATE} events per virtual hour (demo scenario produces 2 914 events per 3 600 s)"
psql_ -q -c "create table $BACKUP as select * from market_events;" >/dev/null
say "demo rows backed up: $(psql_ -tAc "select count(*) from $BACKUP" | tr -d ' \r')"

load() { # $1 = virtual hours
    local hours="$1"
    local count=$(( RATE * hours ))
    local step_us=$(( 3600 * 1000000 / RATE ))
    say ""
    say "== ${hours} virtual hour(s): ${count} events =="
    local started
    started=$(date +%s)
    psql_ -q -c "
        truncate market_events;
        insert into market_events
            (event_id, source_id, source_event_id, revision, event_type, finality, chain_id,
             event_time, observed_at, processed_at, asset_ref, pool_ref, wallet_ref, side,
             quantity, quote_amount, reserve_base, reserve_quote, pool_fee_bps, quality_flags)
        select
            md5(i::text) || md5('d040' || i::text),
            '$TAG', i::text, 0,
            (array['swap','pool_snapshot','liquidity_change'])[1 + (i % 3)],
            'finalized', 'synthetic-1',
            timestamptz '2026-12-01 00:00:00+00' + ((i::bigint * ${step_us}) || ' microseconds')::interval,
            timestamptz '2026-12-01 00:00:00+00' + ((i::bigint * ${step_us}) || ' microseconds')::interval,
            timestamptz '2026-12-01 00:00:00+00' + ((i::bigint * ${step_us}) || ' microseconds')::interval,
            'token:m-' || (i % 500), 'pool:m-' || (i % 400), 'wallet:m-' || (i % 2000),
            case when i % 3 = 0 then 'buy' else null end,
            case when i % 3 = 0 then 1000000 + (i % 5000) else null end,
            case when i % 3 = 0 then 50000000 + ((i % 9000)::bigint * 1000) else null end,
            case when i % 3 <> 0 then 1000000000 + ((i % 70000)::bigint * 1000000) else null end,
            case when i % 3 <> 0 then 50000000000 + ((i % 90000)::bigint * 1000000) else null end,
            30, '[]'::jsonb
        from generate_series(1, ${count}) as g(i);
        analyze market_events;
    " >/dev/null
    say "load took $(( $(date +%s) - started ))s"
}

sizes() {
    say ""
    say "== table sizes =="
    psql_ -tAc "
        select relname
               || ' rows=' || n_live_tup
               || ' total=' || pg_size_pretty(pg_total_relation_size(relid))
               || ' heap=' || pg_size_pretty(pg_relation_size(relid))
               || ' indexes=' || pg_size_pretty(pg_indexes_size(relid))
          from pg_stat_user_tables
         where relname in ('market_events','analysis_runs','outbox_messages','inbox_messages','audit_events')
         order by pg_total_relation_size(relid) desc" | tr -d '\r' | tee -a "$OUT"
    say "index list:"
    psql_ -tAc "select indexrelname || ' ' || pg_size_pretty(pg_relation_size(indexrelid))
                  from pg_stat_user_indexes where relname = 'market_events'
                 order by pg_relation_size(indexrelid) desc" | tr -d '\r' | tee -a "$OUT"
}

latency() {
    say ""
    say "== p95 of the four market endpoints (through the HTTP kernel, 40 requests each) =="
    for path in /api/v1/market/pulse /api/v1/market/pools/new /api/v1/market/liquidity-changes /api/v1/market/tokens; do
        say "-- $path"
        docker compose exec -T web php bench-pulse.php 40 "$path" 2>&1 | tr -d '\r' | tee -a "$OUT"
    done
}

explain() {
    say ""
    say "== EXPLAIN ANALYZE: the queries behind those endpoints =="
    psql_ -c "
        explain (analyze, buffers, costs off)
        select to_char(date_trunc('hour', observed_at), 'YYYY-MM-DD HH24:00:00') as bucket, count(*) as events
          from market_events
         where observed_at >= date_trunc('hour', now()) - interval '5 hours'
         group by 1 order by 1" | tr -d '\r' >> "$OUT"
    psql_ -c "
        explain (analyze, buffers, costs off)
        with first_seen as (
             select pool_ref, min(observed_at) as created_at
               from market_events where pool_ref is not null and pool_ref <> '' group by pool_ref
         )
         select pool_ref, created_at from first_seen order by created_at desc limit 20" | tr -d '\r' >> "$OUT"
    psql_ -c "
        explain (analyze, buffers, costs off)
        select asset_ref, count(*) from market_events
         where observed_at > (select max(observed_at) from market_events) - interval '1 hour'
         group by asset_ref order by 2 desc limit 50" | tr -d '\r' >> "$OUT"
    psql_ -c "
        explain (analyze, buffers, costs off)
        select distinct on (pool_ref) pool_ref, reserve_quote
          from market_events where event_type = 'pool_snapshot' and reserve_quote is not null
         order by pool_ref, observed_at desc, event_id" | tr -d '\r' >> "$OUT"
}

restore() {
    say ""
    say "== restoring the demo feed =="
    psql_ -q -c "truncate market_events; insert into market_events select * from $BACKUP; drop table $BACKUP; analyze market_events;" >/dev/null
    say "demo rows restored: $(psql_ -tAc "select count(*) from market_events" | tr -d ' \r')"
}

load 24
sizes
latency
explain
load 168
sizes
latency
explain
restore
say "boot_id $(cat /proc/sys/kernel/random/boot_id)"
say "done"
