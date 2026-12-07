"""Research worker entrypoint (skeleton).

Contract (spec 3.4, task P-001):
  consume  research.task.v1.<task_type>   (Envelope v1, work-queue stream RESEARCH_TASKS)
  publish  research.result.v1.<task_type> (Envelope v1; causation_id = task message_id)

Every result must carry: code version (git sha), dataset_ref and parameters, so that a research
number can always be traced back to what produced it. Jobs run with CPU/RAM/time limits and never
receive secrets, private keys or production DB credentials.
"""
import json
import sys
import time
from typing import Callable, Dict

Handler = Callable[[dict], dict]
HANDLERS: Dict[str, Handler] = {}


def task(name: str):
    def deco(fn: Handler) -> Handler:
        HANDLERS[name] = fn
        return fn
    return deco


@task("ping")
def ping(payload: dict) -> dict:
    return {"pong": True, "echo": payload}


@task("data_coverage")
def data_coverage(payload: dict) -> dict:
    """Analytics job `data.coverage` (contracts/analytics/v1/jobs.json). Inline events in Phase 0; dataset_ref in D-013."""
    from .coverage import pool_coverage

    return {"pools": pool_coverage(payload["events"], int(payload["max_gap_us"]))}


def handle(envelope: dict) -> dict:
    task_type = envelope["message_type"].rsplit(".", 1)[-1]
    deadline = envelope.get("deadline_us")
    if deadline is not None and time.time() * 1_000_000 > deadline:
        return {"status": "expired"}
    handler = HANDLERS.get(task_type)
    if handler is None:
        return {"status": "unknown_task", "task_type": task_type}
    return {"status": "ok", "result": handler(envelope["payload"])}


if __name__ == "__main__":
    # Phase 0: stdin/stdout mode for tests. NATS transport is task P-001.
    for line in sys.stdin:
        if line.strip():
            print(json.dumps(handle(json.loads(line))))
