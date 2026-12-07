#!/usr/bin/env bash
# Append the deterministic sample-replay hash to the R-001 evidence log and build the return archive.
set -euo pipefail
cd /home/dadj/projects/memeos

H=$(python3 - <<'PY'
import json
print(json.load(open('/tmp/r1.json'))['result_hash'])
PY
)
{
  echo "result_hash: $H"
  echo "two runs of 'make sim-sample' are byte-identical (cmp)"
} >> reports/sprint-01/R-001.log

tail -3 reports/sprint-01/R-001.log
echo "== return archive"
python3 scripts/patchkit.py return --id S01 2>&1 | tail -6
