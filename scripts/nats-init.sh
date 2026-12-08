#!/bin/sh
# Task I-003 + W-031/R-031: create/update the JetStream topology exactly as contracts/nats/*.json describes.
# Idempotent: running it twice changes nothing. Refuses to run if any stream covers the reserved exec.>.
#
# Runs inside the `nats-init` one-shot service (the bash-less nats-box image), so this is POSIX sh.
# Notes on the NATS CLI: `storage` cannot be changed after creation and `retention` wants the CLI
# spelling (workq), not the contract spelling (workqueue) - hence the two argument sets below.
set -eu

STREAMS_FILE="${1:-/contracts/nats/streams.json}"
CONSUMERS_FILE="${2:-/contracts/nats/consumers.json}"
NATS_URL="${3:-${NATS_URL:-nats://nats:4222}}"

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

# ---- durable pull consumers (ADR-0014) -------------------------------------------------------------
# Each consumer is declared in contracts/nats/consumers.json and created here once; services only join.
if [ -f "$CONSUMERS_FILE" ]; then
  echo "nats-init: applying consumers from $CONSUMERS_FILE"
  CONSUMER_COUNT=$(jq '.consumers | length' "$CONSUMERS_FILE")
  j=0
  while [ "$j" -lt "$CONSUMER_COUNT" ]; do
    C_STREAM=$(jq -r ".consumers[$j].stream" "$CONSUMERS_FILE")
    C_DURABLE=$(jq -r ".consumers[$j].durable" "$CONSUMERS_FILE")
    C_FILTER=$(jq -r ".consumers[$j].filter_subject" "$CONSUMERS_FILE")
    C_MAXDELIVER=$(jq -r ".consumers[$j].max_deliver // 5" "$CONSUMERS_FILE")
    C_ACKWAIT=$(jq -r ".consumers[$j].ack_wait_s // 60" "$CONSUMERS_FILE")
    C_DELIVER=$(jq -r ".consumers[$j].deliver_subject // empty" "$CONSUMERS_FILE")

    if nats --server "$NATS_URL" consumer info "$C_STREAM" "$C_DURABLE" >/dev/null 2>&1; then
      # The delivery mode cannot be edited: a leftover push consumer is recreated as pull (ADR-0014).
      C_CURRENT=$(nats --server "$NATS_URL" consumer info "$C_STREAM" "$C_DURABLE" -j 2>/dev/null \
        | jq -r '.config.deliver_subject // empty' || true)
      if [ -z "$C_DELIVER" ] && [ -n "$C_CURRENT" ]; then
        nats --server "$NATS_URL" consumer rm -f "$C_STREAM" "$C_DURABLE" >/dev/null
        nats --server "$NATS_URL" consumer add "$C_STREAM" "$C_DURABLE" \
          --pull --ack explicit --defaults --filter "$C_FILTER" \
          --max-deliver "$C_MAXDELIVER" --wait "${C_ACKWAIT}s" --deliver all >/dev/null
        echo "  recreated pull consumer $C_DURABLE on $C_STREAM [$C_FILTER]"
      elif [ -n "$C_DELIVER" ]; then
        # The delivery mode (pull vs push) cannot be edited, so a push consumer is recreated.
        nats --server "$NATS_URL" consumer rm -f "$C_STREAM" "$C_DURABLE" >/dev/null
        nats --server "$NATS_URL" consumer add "$C_STREAM" "$C_DURABLE" \
          --target "$C_DELIVER" --ack explicit --defaults --filter "$C_FILTER" \
          --max-deliver "$C_MAXDELIVER" --wait "${C_ACKWAIT}s" --deliver all >/dev/null
        echo "  recreated push consumer $C_DURABLE on $C_STREAM -> $C_DELIVER"
      else
        nats --server "$NATS_URL" consumer edit --force "$C_STREAM" "$C_DURABLE" \
          --filter "$C_FILTER" --max-deliver "$C_MAXDELIVER" --wait "${C_ACKWAIT}s" >/dev/null
        echo "  updated consumer $C_DURABLE on $C_STREAM [$C_FILTER]"
      fi
    else
      # A pull consumer is the default in the CLI (--pull); explicit acks are required by ADR-0014.
      if [ -n "$C_DELIVER" ]; then
        nats --server "$NATS_URL" consumer add "$C_STREAM" "$C_DURABLE" \
          --target "$C_DELIVER" --ack explicit --defaults --filter "$C_FILTER" \
          --max-deliver "$C_MAXDELIVER" --wait "${C_ACKWAIT}s" --deliver all >/dev/null
      else
        nats --server "$NATS_URL" consumer add "$C_STREAM" "$C_DURABLE" \
          --pull --ack explicit --defaults --filter "$C_FILTER" \
          --max-deliver "$C_MAXDELIVER" --wait "${C_ACKWAIT}s" --deliver all >/dev/null
      fi
      echo "  created consumer $C_DURABLE on $C_STREAM [$C_FILTER]"
    fi
    j=$((j + 1))
  done
fi

echo "nats-init: done"
