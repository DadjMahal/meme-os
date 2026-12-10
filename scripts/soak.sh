#!/bin/sh
# I-034 — one hour of unattended operation, measured instead of asserted.
#
#   scripts/soak.sh            # full run (60 min, samples at 0/30/60, then the browser pass)
#   SOAK_MINUTES=5 scripts/soak.sh
#
# What it does: lets the real scheduler start the real jobs (nothing is triggered by hand), then checks the
# things a soak is supposed to prove. Every number in the report is read from the database or from Docker —
# there is no "should be fine" anywhere, and a non-zero duplicate/hung/restart counter makes the script exit 1.
set -u

cd "$(dirname "$0")/.." || exit 1

MINUTES=${SOAK_MINUTES:-60}
OUT=${SOAK_OUT:-reports/sprint-02}
START=$(date -u +%Y-%m-%dT%H:%M:%SZ)
PSQL="docker compose exec -T postgres psql -U memeos -d memeos -tAq"

bad=0
note() { printf '  %-34s %s\n' "$1" "$2"; }
fail() { bad=1; printf '  %-34s FAIL: %s\n' "$1" "$2"; }
section() { printf '\n== %s\n' "$1"; }

q() { $PSQL -c "$1" 2>/dev/null | tr -d ' '; }

mem() {
    # Working-set memory of every app-profile container, one line each (MiB).
    docker compose --profile app ps --format '{{.Service}}' 2>/dev/null | while read -r svc; do
        name=$(docker compose --profile app ps --format '{{.Service}} {{.Name}}' | awk -v s="$svc" '$1==s {print $2}' | head -1)
        [ -n "$name" ] || continue
        bytes=$(docker inspect -f '{{.State.Pid}}' "$name" 2>/dev/null)
        [ -n "$bytes" ] || continue
        mib=$(docker stats --no-stream --format '{{.MemUsage}}' "$name" 2>/dev/null | awk '{print $1}')
        echo "$svc $mib"
    done
}

restarts() {
    docker compose --profile app ps --format '{{.Service}}' 2>/dev/null | while read -r svc; do
        name=$(docker compose --profile app ps --format '{{.Service}} {{.Name}}' | awk -v s="$svc" '$1==s {print $2}' | head -1)
        [ -n "$name" ] || continue
        n=$(docker inspect -f '{{.RestartCount}}' "$name" 2>/dev/null)
        echo "$svc ${n:-0}"
    done
}

runs_before=$(q "select count(*) from analysis_runs;")
printf '# I-034 soak — %s\n\nStarted %s UTC, %s minutes, jobs started by the scheduler only.\n' "$(date -u +%Y-%m-%d)" "$START" "$MINUTES"
printf '\nruns before: %s\n' "$runs_before"

# Baseline for the restart check: only restarts that happen AFTER this line count against the soak.
# The snapshot lives with the other run artefacts (not /tmp): work files belong in the repo or ~/Desktop/FreePi.
RESTART_SNAPSHOT="$OUT/soak-restarts-0.txt"
mkdir -p "$OUT"
restarts > "$RESTART_SNAPSHOT"
printf 'restart baseline taken (%s containers)\n' "$(wc -l < "$RESTART_SNAPSHOT" | tr -d ' ')"

printf '\n== t+0 memory (MiB)\n'
mem | tee "reports/sprint-03/soak-mem-0.txt"

if [ "$MINUTES" -ge 30 ]; then
    half=$((MINUTES / 2))
    printf '\n(waiting %s min)\n' "$half"
    sleep $((half * 60))
    printf '\n== t+%s memory (MiB)\n' "$half"
    mem | tee "reports/sprint-03/soak-mem-half.txt"
fi

if [ "$MINUTES" -gt 0 ]; then
    rest=$((MINUTES - MINUTES / 2))
    printf '\n(waiting %s min)\n' "$rest"
    sleep $((rest * 60))
fi

END=$(date -u +%Y-%m-%dT%H:%M:%SZ)
printf '\n== t+%s memory (MiB)\n' "$MINUTES"
mem | tee "reports/sprint-03/soak-mem-end.txt"

section "runs per job during the soak"
$PSQL -c "select job_key, status, count(*) from analysis_runs where claimed_at_s >= extract(epoch from timestamptz '$START') group by 1,2 order by 1,2;" 2>/dev/null

section "each enabled job started from its OWN trigger (no manual run)"
total=0
succeeded=0
for job in $(python3 - <<'PY'
import io, json
doc = json.load(io.open("contracts/analytics/v1/jobs.json", encoding="utf-8"))
print(" ".join(j["key"] for j in doc["jobs"] if j["enabled"] is True))
PY
); do
    total=$((total + 1))
    n=$(q "select count(*) from analysis_runs where job_key='$job' and status='succeeded' and trigger <> 'manual';")
    last=$(q "select coalesce(trigger,'?') from analysis_runs where job_key='$job' order by claimed_at_s desc limit 1;")
    if [ "${n:-0}" -gt 0 ]; then
        succeeded=$((succeeded + 1))
        note "$job" "succeeded=${n} (last trigger: ${last})"
    else
        fail "$job" "no succeeded run from its own trigger (last trigger: ${last})"
    fi
done
note "enabled jobs with a succeeded own-trigger run" "$succeeded / $total"

section "no duplicate windows"
dupes=$(q "select count(*) from (select dedupe_key from analysis_runs group by dedupe_key having count(*) > 1) d;")
if [ "${dupes:-1}" = "0" ]; then note "duplicate dedupe_key" 0; else fail "duplicate dedupe_key" "${dupes:-?}"; fi

section "nothing stuck in running"
stuck=$(q "select count(*) from analysis_runs where status in ('claimed','running') and claimed_at_s < extract(epoch from now()) - 1800;")
if [ "${stuck:-1}" = "0" ]; then note "runs older than 30 min still active" 0; else fail "runs older than 30 min still active" "${stuck:-?}"; fi

section "outbox drained"
pending=$(q "select count(*) from outbox_messages where status='pending';")
if [ "${pending:-1}" = "0" ]; then note "outbox pending" 0; else fail "outbox pending" "${pending:-?}"; fi

section "consumers caught up"
jsz=$(docker compose exec -T web curl -s --max-time 5 'http://nats:8222/jsz?streams=true&consumers=true' 2>/dev/null)
if [ -z "$jsz" ]; then
    fail "nats jsz" "no answer from the monitoring port"
else
    # The monitoring JSON nests streams under account_details[].stream_detail[]; a top-level "streams" key is only
    # a COUNT, so reading pending from it would always be 0 and prove nothing.
    pend=$(printf '%s' "$jsz" | python3 -c 'import json,sys;d=json.load(sys.stdin);print(sum(int(c.get("num_pending") or 0) for a in d.get("account_details") or [] for s in a.get("stream_detail") or [] for c in s.get("consumer_detail") or []))' 2>/dev/null)
    ackpend=$(printf '%s' "$jsz" | python3 -c 'import json,sys;d=json.load(sys.stdin);print(sum(int(c.get("num_ack_pending") or 0) for a in d.get("account_details") or [] for s in a.get("stream_detail") or [] for c in s.get("consumer_detail") or []))' 2>/dev/null)
    if [ "${pend:-1}" = "0" ]; then note "consumer num_pending" 0; else fail "consumer num_pending" "${pend:-?}"; fi
    if [ "${ackpend:-1}" = "0" ]; then note "consumer num_ack_pending" 0; else fail "consumer num_ack_pending" "${ackpend:-?}"; fi
fi

section "containers did not restart DURING the soak"
# A container's RestartCount is cumulative for its whole life, so comparing it against zero would fail on any
# container that ever restarted before today. What a soak can honestly claim is "no new restart while it ran",
# which is the difference between the snapshot taken at t+0 and the one taken now.
restarts | while read -r svc n; do
    prev=$(awk -v s="$svc" '$1==s {print $2}' "$RESTART_SNAPSHOT" 2>/dev/null)
    prev=${prev:-0}
    delta=$((n - prev))
    if [ "$delta" -le 0 ]; then
        note "$svc restarts during soak" "$delta (total since start: $n)"
    else
        echo "  $svc restarts during soak FAIL: +$delta (total since start: $n)"
    fi
done
restarted=$(restarts | while read -r svc n; do
    prev=$(awk -v s="$svc" '$1==s {print $2}' "$RESTART_SNAPSHOT" 2>/dev/null)
    [ $((n - ${prev:-0})) -gt 0 ] && echo "$svc"
done | wc -l | tr -d ' ')
if [ "$restarted" != "0" ]; then bad=1; fi

section "browser pass (F-030) still green"
if docker compose --profile tools run --rm screenshots node scripts/ui-smoke.mjs --base http://web:8000 --label internal --out reports/sprint-02/screens/internal >reports/sprint-03/soak-smoke.log 2>&1; then
    note "ui-smoke" "green"
else
    fail "ui-smoke" "see reports/sprint-03/soak-smoke.log"
fi

printf '\nfinished %s UTC\n' "$END"
if [ "$bad" -ne 0 ]; then
    printf 'RESULT: FAIL (see the FAIL lines above)\n'
    exit 1
fi
printf 'RESULT: OK\n'
