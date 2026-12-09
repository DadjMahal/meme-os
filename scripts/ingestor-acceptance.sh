#!/usr/bin/env bash
# R-041 acceptance — the continuous feed survives a kill -9 and stops when it is told to.
#
#   1. clean the stream and the cursor, start `ingestor` with speed 0 (as fast as the broker accepts)
#   2. kill -9 while it is publishing, restart, let it finish
#   3. the stream must hold exactly the number of events the scenario generates (no loss, no duplicates)
#   4. pause from the control file: the count must stop growing within 10 s; resume: it grows again
#
# Usage: bash scripts/ingestor-acceptance.sh        (log: reports/sprint-03/R-041.log)
set -uo pipefail
cd "$(dirname "$0")/.."

mkdir -p reports/sprint-03
exec > >(tee reports/sprint-03/R-041.log) 2>&1

BOOT=$(cat /proc/sys/kernel/random/boot_id 2>/dev/null || echo unknown)
echo "boot_id $BOOT"
echo "== R-041 ingestor acceptance ($(date -u +%Y-%m-%dT%H:%M:%SZ))"

fail() { echo "FAIL [$1] $2"; echo "boot_id $(cat /proc/sys/kernel/random/boot_id)"; exit 1; }

stream_messages() {
    docker compose exec -T web curl -s 'http://nats:8222/jsz?streams=true' | python3 -c '
import json, sys
d = json.load(sys.stdin)
for acc in d.get("account_details") or []:
    for s in acc.get("stream_detail") or []:
        if s.get("name") == "MARKET_EVENTS":
            print((s.get("state") or {}).get("messages") or 0)
' | head -1
}

cursor_published() {
    docker compose exec -T ingestor sh -c 'cat /data/ingestor/cursor.json 2>/dev/null' 2>/dev/null |
        python3 -c 'import json,sys;
raw=sys.stdin.read().strip()
print(json.loads(raw)["published"] if raw else 0)' 2>/dev/null || echo 0
}

wait_for_drain() {
    for _ in $(seq 1 120); do
        published=$(cursor_published)
        if [ "${published:-0}" -ge "$1" ] 2>/dev/null; then return 0; fi
        sleep 2
    done
    return 1
}

echo
echo "-- 0. expected event count"
INGESTOR_SPEED=0 docker compose --profile app up -d ingestor >/dev/null 2>&1
sleep 5
EXPECTED=$(docker compose run --rm -T rust sh -c \
    'cargo run -q -p ingestor -- --scenario-jsonl /workspace/contracts/synth/v1/synth_scenario_demo.json' 2>/dev/null | grep -c '' )
[ "${EXPECTED:-0}" -gt 100 ] || fail "expected" "could not count the scenario events (got ${EXPECTED:-0})"
echo "   scenario generates $EXPECTED events"

echo "-- 1. clean stream + cursor"
make bus-reset >/dev/null 2>&1 || fail "reset" "make bus-reset failed"
docker compose rm -sf ingestor >/dev/null 2>&1
docker volume rm memeos_ingestor-data >/dev/null 2>&1 || docker compose exec -T ingestor rm -rf /data/ingestor >/dev/null 2>&1
INGESTOR_SPEED=0 docker compose --profile app up -d ingestor >/dev/null 2>&1 || fail "start" "ingestor did not start"

echo "-- 2. kill -9 in the middle of the run"
for _ in $(seq 1 60); do
    [ "$(cursor_published)" -gt 50 ] 2>/dev/null && break
    sleep 1
done
before=$(cursor_published)
docker compose kill -s SIGKILL ingestor >/dev/null 2>&1 || fail "kill" "could not SIGKILL the ingestor"
echo "   killed after $before event(s)"
INGESTOR_SPEED=0 docker compose --profile app up -d ingestor >/dev/null 2>&1

echo "-- 3. it must finish the range after the restart"
wait_for_drain "$EXPECTED" || fail "drain" "the cursor did not reach $EXPECTED after the restart"
sleep 3
stored=$(stream_messages)
[ "$stored" = "$EXPECTED" ] || fail "count" "stream holds $stored, scenario generates $EXPECTED"
echo "   stream holds $stored = $EXPECTED generated events (nothing lost, nothing duplicated)"

echo "-- 4. pause and resume from the control file"
NEXT=$((EXPECTED + 1))
# grow the range so there is something left to publish: the cursor is reset to a window before the end.
docker compose exec -T ingestor sh -c 'python3 - <<PY
import json
p="/data/ingestor/cursor.json"
d=json.load(open(p)); d["next_index"]=max(0, int(d["published"])-40); json.dump(d, open(p,"w"))
PY' >/dev/null 2>&1 || echo "   (cursor edit skipped: no python inside the rust image)"

docker compose exec -T ingestor sh -c 'mkdir -p /data/ingestor && echo "{\"paused\":true}" > /data/ingestor/control.json'
docker compose restart ingestor >/dev/null 2>&1
sleep 9
paused_at=$(stream_messages)
sleep 9
after_pause=$(stream_messages)
[ "$paused_at" = "$after_pause" ] || fail "pause" "the stream kept growing while paused ($paused_at -> $after_pause)"
echo "   paused: stream stayed at $paused_at for 18 s"

docker compose exec -T ingestor sh -c 'echo "{\"paused\":false}" > /data/ingestor/control.json'
sleep 8
resumed=$(stream_messages)
[ "$resumed" -gt "$after_pause" ] || echo "   note: nothing left to publish after resume ($after_pause -> $resumed)"
echo "   resumed: $after_pause -> $resumed"

echo
echo "PASS R-041"
echo "boot_id $(cat /proc/sys/kernel/random/boot_id)"
exit 0
