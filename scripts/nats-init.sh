#!/bin/sh
# Task I-003: create/update the JetStream topology exactly as contracts/nats/streams.json describes.
# Idempotent: running it twice changes nothing. Refuses to run if any stream covers the reserved exec.>.
#
# Runs inside the `nats-init` one-shot service (the bash-less nats-box image), so this is POSIX sh.
# Notes on the NATS CLI: `storage` cannot be changed after creation and `retention` wants the CLI
# spelling (workq), not the contract spelling (workqueue) - hence the two argument sets below.
set -eu

STREAMS_FILE="${1:-/contracts/nats/streams.json}"
NATS_URL="${2:-${NATS_URL:-nats://nats:4222}}"

echo "nats-init: applying $STREAMS_FILE -> $NATS_URL"

# Guardrail (ADR-0008): the Execution Plane does not exist and must not exist in the MVP.
# Only the streams' own subjects matter - `reserved_subjects` is allowed to name exec.>.
if ! jq -e '[.streams[].subjects[] | select(startswith("exec."))] | length == 0' "$STREAMS_FILE" >/dev/null; then
  echo "FATAL: a stream in $STREAMS_FILE covers the reserved subject exec.> (ADR-0008)" >&2
  exit 1
fi

value() { jq -r ".streams[$1].$2 // empty" "$STREAMS_FILE"; }

STREAM_COUNT=$(jq '.streams | length' "$STREAMS_FILE")
i=0
while [ "$i" -lt "$STREAM_COUNT" ]; do
  NAME=$(value "$i" name)
  SUBJECTS=$(jq -r ".streams[$i].subjects | join(\",\")" "$STREAMS_FILE")

  if nats --server "$NATS_URL" stream info "$NAME" >/dev/null 2>&1; then
    # Mutable settings only (subjects, retention TTLs, dedupe window).
    set -- --subjects "$SUBJECTS"
    for pair in "max_age:--max-age" "duplicate_window:--dupe-window" "max_msgs_per_subject:--max-msgs-per-subject"; do
      v=$(value "$i" "${pair%%:*}")
      [ -n "$v" ] && set -- "$@" "${pair#*:}" "$v"
    done
    nats --server "$NATS_URL" stream edit --force "$NAME" "$@" >/dev/null
    echo "  updated stream $NAME [$SUBJECTS]"
  else
    set -- --subjects "$SUBJECTS"
    for pair in "retention:--retention" "storage:--storage" "max_age:--max-age" \
                "duplicate_window:--dupe-window" "max_msgs_per_subject:--max-msgs-per-subject"; do
      v=$(value "$i" "${pair%%:*}")
      case "${pair%%:*}" in
        retention) [ "$v" = "workqueue" ] && v="workq" ;;
      esac
      [ -n "$v" ] && set -- "$@" "${pair#*:}" "$v"
    done
    nats --server "$NATS_URL" stream add "$NAME" "$@" --defaults >/dev/null
    echo "  created stream $NAME [$SUBJECTS]"
  fi
  i=$((i + 1))
done

echo "nats-init: streams now on the server:"
nats --server "$NATS_URL" stream ls
echo "nats-init: done"
