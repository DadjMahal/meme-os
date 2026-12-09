#!/usr/bin/env bash
# Task R-030a / S-001: end-to-end proof that the bus is real.
#
#   POST /api/v1/simulations/sample (as the demo analyst)
#     -> simulation_runs row (queued) + audit + outbox        (Laravel, one transaction)
#     -> bus:relay publishes sim.cmd.v1.start to JetStream
#     -> sim-runner consume -> replay -> sim.evt.v1.<run>.{accepted,completed}
#     -> bus:consume -> inbox -> simulation_runs.status = completed with result_hash
#
# It then proves reproducibility: the hash must equal the file-mode `make sim-sample` hash and a second
# run with the same config must produce the same hash again.
#
# Usage: ./scripts/e2e-sim.sh [base-url]     (default http://127.0.0.1:8000)
set -euo pipefail
cd "$(dirname "$0")/.."

# Options (R-030a / R-031 acceptance):
#   --with-restart              restart sim-runner right after the command is published
#   --start-runner-after <sec>  sim-runner is stopped now and started again after <sec> seconds
#   --start-consumer-after <sec> bus-consumer is stopped now and started again after <sec> seconds
BASE="http://127.0.0.1:1003"
RESTART_RUNNER=0
START_RUNNER_AFTER=0
START_CONSUMER_AFTER=0
while [ $# -gt 0 ]; do
  case "$1" in
    --with-restart) RESTART_RUNNER=1; shift ;;
    --start-runner-after) START_RUNNER_AFTER="${2:-60}"; shift 2 ;;
    --start-consumer-after) START_CONSUMER_AFTER="${2:-60}"; shift 2 ;;
    http*) BASE="$1"; shift ;;
    *) shift ;;
  esac
done
EMAIL="${MEMEOS_DEMO_EMAIL:-analyst@memeos.local}"
PASSWORD="${MEMEOS_DEMO_PASSWORD:-memeos-demo-only}"
JAR="$(mktemp)"
trap 'rm -f "$JAR"' EXIT

psql_q() { docker compose exec -T postgres psql -U memeos -d memeos -tAc "$1" | tr -d '\r'; }

csrf() {
  # Laravel puts the token in the XSRF-TOKEN cookie (URL-encoded).
  grep XSRF-TOKEN "$JAR" | tail -1 | awk '{print $7}' | python3 -c "import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))"
}

echo "== 1. login as $EMAIL"
curl -s -c "$JAR" -o /dev/null "$BASE/login"
TOKEN=$(csrf)
curl -s -b "$JAR" -c "$JAR" -o /dev/null -w "   login: %{http_code}\n" \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "X-Requested-With: XMLHttpRequest" \
  -H "X-XSRF-TOKEN: $TOKEN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}" "$BASE/login"

echo "== 2. POST /api/v1/simulations/sample"
TOKEN=$(csrf)
RESP=$(curl -s -b "$JAR" -c "$JAR" -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "X-Requested-With: XMLHttpRequest" -H "X-XSRF-TOKEN: $TOKEN" -H "Referer: $BASE/os" -H "Origin: $BASE" -X POST "$BASE/api/v1/simulations/sample")
echo "   $RESP"
RUN_ID=$(printf '%s' "$RESP" | python3 -c "import json,sys;print(json.load(sys.stdin)['data']['id'])")
echo "   run_id=$RUN_ID"

if [ "$RESTART_RUNNER" = "1" ]; then
  echo "   [acceptance] restarting sim-runner now that the command is published"
  docker compose --profile app restart sim-runner >/dev/null 2>&1 || true
fi
if [ "$START_CONSUMER_AFTER" != "0" ]; then
  docker compose --profile app stop bus-consumer >/dev/null 2>&1
fi

if [ "$START_RUNNER_AFTER" != "0" ]; then
  echo "   [acceptance] sim-runner is down; starting it in ${START_RUNNER_AFTER}s"
  ( sleep "$START_RUNNER_AFTER"; docker compose --profile app start sim-runner >/dev/null 2>&1 ) &
fi

if [ "$START_CONSUMER_AFTER" != "0" ]; then
  echo "   [acceptance] bus-consumer is down; starting it in ${START_CONSUMER_AFTER}s"
  ( sleep "$START_CONSUMER_AFTER"; docker compose --profile app start bus-consumer >/dev/null 2>&1 ) &
fi

echo "== 3. waiting for sim-runner -> bus:consume (max 30 s)"
WAIT_SECONDS=$((30 + START_RUNNER_AFTER + START_CONSUMER_AFTER + 60))
for _ in $(seq 1 "$WAIT_SECONDS"); do
  STATUS=$(psql_q "select status from simulation_runs where id = '$RUN_ID'")
  if [ "$STATUS" = "completed" ] || [ "$STATUS" = "failed" ]; then break; fi
  sleep 1
done
STATUS=$(psql_q "select status from simulation_runs where id = '$RUN_ID'")
HASH=$(psql_q "select coalesce(result_hash,'') from simulation_runs where id = '$RUN_ID'")
echo "   status=$STATUS result_hash=${HASH:-<empty>}"
[ "$STATUS" = "completed" ] || { echo "FAIL: run did not complete (status=$STATUS)"; docker compose logs --tail=30 sim-runner bus-consumer; exit 1; }
[ -n "$HASH" ] || { echo "FAIL: completed run has no result_hash"; exit 1; }

echo "== 4. same hash as the file-mode replay (make sim-sample)"
FILE_HASH=$(docker compose run --rm rust cargo run -q -p sim-runner -- /workspace/contracts/fixtures/market_events_sample.jsonl /workspace/contracts/fixtures/run_config_sample.json 2>/dev/null \
  | python3 -c "import json,sys;print(json.load(sys.stdin)['result_hash'])")
echo "   file mode: $FILE_HASH"
[ "$FILE_HASH" = "$HASH" ] || { echo "FAIL: hashes differ (bus=$HASH file=$FILE_HASH) - do NOT tune the code, report it"; exit 1; }

echo "== 5. a second run with the same config gives the same hash"
TOKEN=$(csrf)
RESP2=$(curl -s -b "$JAR" -c "$JAR" -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "X-Requested-With: XMLHttpRequest" -H "X-XSRF-TOKEN: $TOKEN" -H "Referer: $BASE/os" -H "Origin: $BASE" -X POST "$BASE/api/v1/simulations/sample")
RUN2=$(printf '%s' "$RESP2" | python3 -c "import json,sys;print(json.load(sys.stdin)['data']['id'])")
for _ in $(seq 1 30); do
  S2=$(psql_q "select status from simulation_runs where id = '$RUN2'")
  if [ "$S2" = "completed" ] || [ "$S2" = "failed" ]; then break; fi
  sleep 1
done
HASH2=$(psql_q "select coalesce(result_hash,'') from simulation_runs where id = '$RUN2'")
echo "   second run: status=$(psql_q "select status from simulation_runs where id = '$RUN2'") hash=$HASH2"
[ "$HASH2" = "$HASH" ] || { echo "FAIL: the same config produced a different result_hash"; exit 1; }

echo "== 6. audit + outbox + inbox evidence"
psql_q "select action || ' ' || entity_type || ' ' || entity_id from audit_events where entity_id = '$RUN_ID'" | sed 's/^/   audit: /'
psql_q "select subject || ' ' || status from outbox_messages where envelope::text like '%$RUN_ID%' order by subject" | sed 's/^/   outbox: /'
psql_q "select subject from inbox_messages where idempotency_key like '%$RUN_ID%'" | sed 's/^/   inbox: /'

echo "E2E OK: $RUN_ID completed with result_hash $HASH (reproducible)"
