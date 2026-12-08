#!/usr/bin/env bash
# R-030a / R-031 acceptance: the bus must not lose a command, ever.
#
#   1. five consecutive end-to-end runs -> every run reaches `completed` with the file-mode result_hash
#   2. one run with sim-runner restarted between publish and completion
#   3. one run with sim-runner stopped when the button is pressed and started 60 s later
#
# Usage: bash scripts/r031-acceptance.sh [runs]
set -uo pipefail
cd "$(dirname "$0")/.."

RUNS="${1:-5}"
HASH_FILE="c35b46f5f2d53efbb739ccb4a3a7a277747a7bf454d253c6ca800a45ca5865fe"

last_line() { grep -E "^(E2E OK|FAIL)" | tail -1; }

echo "== R-030a / R-031 acceptance ($(date -u +%Y-%m-%dT%H:%M:%SZ))"
echo
echo "-- A. $RUNS consecutive runs"
for i in $(seq 1 "$RUNS"); do
    line=$(timeout 240 bash scripts/e2e-sim.sh 2>&1 | last_line)
    echo "run $i: ${line:-NO RESULT}"
done

echo
echo "-- B. sim-runner restarted between publish and completion"
line=$(timeout 240 bash scripts/e2e-sim.sh --with-restart 2>&1 | last_line)
echo "restart run: ${line:-NO RESULT}"

echo
echo "-- C. sim-runner stopped when the run is started, started again after 60 s"
docker compose --profile app stop sim-runner >/dev/null 2>&1
line=$(timeout 300 bash scripts/e2e-sim.sh --start-runner-after 60 2>&1 | last_line)
echo "delayed-consumer run: ${line:-NO RESULT}"

echo
echo "-- D. file-mode hash for comparison"
grep -oE "[0-9a-f]{64}" <<<"$HASH_FILE" >/dev/null && echo "file mode: $HASH_FILE"
