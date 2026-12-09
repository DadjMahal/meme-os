"""I-039 helper: read the NATS monitoring JSON on stdin and print streams/consumers.

Exit code 1 when a consumer holds unacknowledged deliveries (that is a stalled bus); redelivery history
so `make doctor` can fail without parsing prose.
"""

import json
import sys


def main() -> int:
    try:
        doc = json.load(sys.stdin)
    except Exception:
        print("  nats monitoring             FAIL: unreadable JSON")
        return 2

    streams = []
    for account in doc.get("account_details") or []:
        streams.extend(account.get("stream_detail") or [])

    if not streams:
        print("  nats monitoring             FAIL: no streams")
        return 2

    attention = 0
    total_msgs = 0
    for stream in streams:
        state = stream.get("state") or {}
        total_msgs += int(state.get("messages") or 0)
        print("  stream %-20s msgs=%s" % (stream.get("name"), state.get("messages")))
        for consumer in stream.get("consumer_detail") or []:
            ack = int(consumer.get("num_ack_pending") or 0)
            red = int(consumer.get("num_redelivered") or 0)
            # num_redelivered is cumulative history; only unacked deliveries mean the consumer is stalled.
            flag = "   <-- attention (unacked deliveries)" if ack else ""
            if ack:
                attention += 1
            print(
                "    consumer %-18s pending=%s ack_pending=%s redelivered=%s%s"
                % (consumer.get("name"), consumer.get("num_pending"), ack, red, flag)
            )

    print("  %-28s %s" % ("messages in streams", total_msgs))
    return 1 if attention else 0


if __name__ == "__main__":
    sys.exit(main())
