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
    """Analytics job `data.coverage` (contracts/analytics/v1/jobs.json).

    The task carries a `dataset_ref` (D-013), not the rows: the worker resolves the reference inside the
    allowed roots and reads the JSONL itself, so the bus never carries a dataset and the result can name
    exactly what it read. `events` is still accepted so a unit test can call the handler directly.
    """
    from .coverage import pool_coverage
    from .dataset import DatasetError, load_events

    max_gap_us = int(payload.get("max_gap_us") or 60_000_000)
    dataset_ref = payload.get("dataset_ref")
    if dataset_ref:
        try:
            events = load_events(str(dataset_ref))
        except DatasetError as e:
            return {"pools": {}, "dataset_ref": dataset_ref, "events": 0, "error": str(e)}
    else:
        events = payload.get("events") or []

    return {
        "pools": pool_coverage(events, max_gap_us),
        "dataset_ref": dataset_ref,
        "events": len(events),
    }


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
