#!/usr/bin/env bash
# Task I-002: the one gate. Every step runs in the same container images as CI; the script stops at
# the first failure and tells you which step broke. `make verify` is exactly `bash scripts/verify.sh`.
#
#   1. Python reference model + contract tests
#   2. generated fixtures are committed and deterministic (regenerate, then `git diff` must be empty)
#   3. Rust: fmt --check, clippy -D warnings, tests (including the 18 shared fill-model vectors)
#   4. sample replay twice, byte-identical (reproducibility proof)
#   5. Laravel: php artisan test on PostgreSQL
#   6. Vue shell: vue-tsc --noEmit + production build
#   7. guardrails: no secrets in the tree, sim-core stays pure, live execution flag is false
#   8. UI registry totals (live / partial / mock out of 37)
set -uo pipefail
cd "$(dirname "$0")/.."

UID_GID="$(id -u):$(id -g)"
STEP=0
FAILED=""

step() {
  STEP=$((STEP + 1))
  printf '\n\033[1m== %d. %s\033[0m\n' "$STEP" "$1"
}

fail() {
  FAILED="$1"
  printf '\n\033[31mVERIFY FAILED at step %d: %s\033[0m\n' "$STEP" "$1" >&2
  exit 1
}

step "Python reference model (tests/test_*.py)"
docker compose run --rm research || fail "Python tests"

step "Fixtures are deterministic and committed"
docker compose run --rm research sh -c 'python tools/gen_fill_vectors.py >/dev/null && python tools/gen_sample_events.py >/dev/null && python tools/gen_planner_vectors.py >/dev/null && python tools/gen_ui_fixtures.py >/dev/null && python ../../scripts/build_ui_preview.py >/dev/null' \
  || fail "fixture generators"
git diff --quiet -- contracts ui-preview || fail "generated artefacts differ from the committed ones (run 'make fixtures' and commit)"

step "Rust: fmt, clippy -D warnings, tests"
docker compose run --rm rust sh -c 'cargo fmt --all -- --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace' \
  || fail "Rust workspace"

step "Sample replay is reproducible (two runs, byte-identical)"
docker compose run --rm rust cargo run -q -p sim-runner -- /workspace/contracts/fixtures/market_events_sample.jsonl /workspace/contracts/fixtures/run_config_sample.json > /tmp/memeos-replay-a.json \
  || fail "sim-runner run 1"
docker compose run --rm rust cargo run -q -p sim-runner -- /workspace/contracts/fixtures/market_events_sample.jsonl /workspace/contracts/fixtures/run_config_sample.json > /tmp/memeos-replay-b.json \
  || fail "sim-runner run 2"
cmp -s /tmp/memeos-replay-a.json /tmp/memeos-replay-b.json || fail "replay is not reproducible (cmp differs)"
python3 - <<'PY' || fail "result_hash is missing from the replay output"
import json
d = json.load(open('/tmp/memeos-replay-a.json'))
assert d.get('result_hash'), 'result_hash missing'
print('   result_hash sample-replay:', d['result_hash'])
PY

step "Laravel: php artisan test (PostgreSQL)"
docker compose run --rm --user "$UID_GID" web-tools sh -c 'php artisan test' || fail "php artisan test"

step "Vue shell: vue-tsc --noEmit + npm run build"
docker compose run --rm node-tools sh -c 'npx vue-tsc --noEmit && npm run build' || fail "vue-tsc / vite build"
docker compose run --rm node-tools sh -c '! ls public/build/assets | grep -q "^Welcome-"' \
  || fail "the starter kit Welcome page is still in the build (W-200)"

# R-200: the bus proof belongs to the gate, not to a log written days ago. Five end-to-end runs,
# one restarted consumer, one late consumer, then num_ack_pending 0 and an empty DLQ.
step "Bus acceptance (R-034's proof, repeated on this HEAD)"
bash scripts/bus-acceptance.sh 5 > reports/sprint-04/bus-acceptance.log 2>&1 \
  || fail "bus acceptance (see reports/sprint-04/bus-acceptance.log)"

step "Guardrails (secrets, determinism boundary, live execution flag)"
if git ls-files | grep -E '(^|/)\.env$|\.pem$|\.key$|keypair.*\.json$|(^|/)id\.json$'; then
  fail "a .env or key file is tracked by git"
fi
if git grep -nEI '(BEGIN (RSA|EC|OPENSSH) PRIVATE KEY|sk-[A-Za-z0-9]{32,})' -- . ':!.github/workflows/ci.yml'; then
  fail "key material in the tree"
fi
if grep -RnE 'SystemTime|Instant::now|std::thread|tokio|rand::|HashMap|f32|f64' services/rust/crates/sim-core/src; then
  fail "sim-core determinism boundary is broken"
fi
grep -q "'enabled' => false" apps/web/config/memeos.php || fail "live execution flag is not a literal false"

step "UI smoke (browser)"
make -s ui-smoke > reports/sprint-04/ui-smoke.log 2>&1 || fail "ui-smoke (see reports/sprint-04/ui-smoke.log)"

step "UI registry totals"
python3 - <<'PY' || fail "registry counters"
import json
doc = json.load(open('contracts/ui/v1/resources.json'))
counts = {'live': 0, 'partial': 0, 'mock': 0}
for res in doc['resources'].values():
    counts[res['status']] = counts.get(res['status'], 0) + 1
total = sum(counts.values())
print('   UI registry: live %d, partial %d, mock %d of %d' % (counts['live'], counts['partial'], counts['mock'], total))
PY

printf '\n\033[32mVERIFY OK: %d steps passed\033[0m\n' "$STEP"

# I-201: the gate says what it means — success is exit 0, a failed step exits 1 via fail().
exit 0
