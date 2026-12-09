#!/usr/bin/env bash
# R-034 — the bus acceptance with an exit code: run it, read PASS N/N.
#
#   bash scripts/bus-acceptance.sh [N=5]      -> reports/sprint-03/R-034.log by the caller's redirect
#
# Steps:
#   1. make bus-reset (dev): streams drained, consumers recreated, inbox and unsent outbox cleared
#   2. N consecutive end-to-end runs, each `completed` with the file-mode result_hash
#   3. one run with bus-consumer restarted between publish and completion
#   4. one run with bus-consumer stopped while the command is published, started afterwards
#   5. the bus must end clean: no unacked deliveries, empty DLQ
#
# Any mismatch exits 1 and names the step that failed.
set -uo pipefail
cd "$(dirname "$0")/.."

RUNS="${1:-5}"
BASE="http://127.0.0.1:$(sed -n 's/^WEB_PORT=//p' .env 2>/dev/null || echo 1003)"
EXPECTED_HASH="c35b46f5f2d53efbb739ccb4a3a7a277747a7bf454d253c6ca800a45ca5865fe"
BOOT_START=$(cat /proc/sys/kernel/random/boot_id 2>/dev/null || echo unknown)
LOG="reports/sprint-03/R-034.log"

mkdir -p reports/sprint-03
exec > >(tee "$LOG") 2>&1

step_fail() { echo "FAIL [$1] $2"; echo "boot_id $BOOT_START"; exit 1; }
boot() { echo "boot_id $1"; }

boot "$BOOT_START"
echo "== R-034 bus acceptance ($(date -u +%Y-%m-%dT%H:%M:%SZ)) base=$BASE runs=$RUNS"

echo
echo "-- step 1: make bus-reset"
make bus-reset >/dev/null 2>&1 || step_fail "reset" "make bus-reset failed"

echo "-- step 2: $RUNS consecutive runs"
pass=0
for i in $(seq 1 "$RUNS"); do
    out=$(bash scripts/e2e-sim.sh 2>&1)
    line=$(printf '%s\n' "$out" | grep -E '^(E2E OK|FAIL)' | tail -1)
    hash=$(printf '%s\n' "$out" | grep -oE 'result_hash [0-9a-f]{64}' | tail -1 | awk '{print $2}')
    if printf '%s' "$line" | grep -q '^E2E OK' && [ "$hash" = "$EXPECTED_HASH" ]; then
        pass=$((pass + 1))
        echo "   run $i: completed, hash $hash"
    else
        echo "   run $i: FAILED (${line:-no verdict}, hash ${hash:-none})"
    fi
done
[ "$pass" = "$RUNS" ] || step_fail "runs" "$pass/$RUNS runs completed with the expected result_hash"

echo "-- step 3: restart bus-consumer between publish and completion"
out=$(bash scripts/e2e-sim.sh 2>&1 & sleep 3; docker compose restart bus-consumer >/dev/null 2>&1; wait)
line=$(printf '%s\n' "$out" | grep -E '^(E2E OK|FAIL)' | tail -1)
printf '%s' "$line" | grep -q '^E2E OK' || step_fail "restart" "run failed when bus-consumer restarted mid-flight"
echo "   restart mid-flight: $line"

echo "-- step 4: consumer started after the command was published"
out=$(bash scripts/e2e-sim.sh --start-consumer-after 20 2>&1)
line=$(printf '%s\n' "$out" | grep -E '^(E2E OK|FAIL)' | tail -1)
printf '%s' "$line" | grep -q '^E2E OK' || step_fail "late-consumer" "run failed when the consumer started late"
echo "   late consumer: $line"

echo "-- step 5: the bus must end clean"
jsz=$(docker compose exec -T web curl -s --max-time 5 'http://nats:8222/jsz?streams=true&consumers=true')
acks=$(printf '%s' "$jsz" | python3 -c '
import json, sys
d = json.load(sys.stdin)
total = 0
for acc in d.get("account_details") or []:
    for s in acc.get("stream_detail") or []:
        for c in s.get("consumer_detail") or []:
            total += int(c.get("num_ack_pending") or 0)
print(total)
')
[ "$acks" = "0" ] || step_fail "clean" "num_ack_pending = $acks (a consumer is holding unacked deliveries)"

dlq=$(docker compose exec -T web curl -s --max-time 5 'http://nats:8222/jsz?streams=true' | python3 -c '
import json, sys
d = json.load(sys.stdin)
for acc in d.get("account_details") or []:
    for s in acc.get("stream_detail") or []:
        if s.get("name") == "DLQ":
            print((s.get("state") or {}).get("messages") or 0)
' | head -1)
[ "${dlq:-1}" = "0" ] || step_fail "clean" "DLQ stream holds ${dlq:-unknown} message(s)"
echo "   num_ack_pending=0, DLQ=0"

echo
echo "PASS $pass/$pass"
boot "$(cat /proc/sys/kernel/random/boot_id 2>/dev/null || echo unknown)"
exit 0
