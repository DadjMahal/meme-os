"""Research worker in NATS mode (D-013 / P-001).

One durable PULL consumer (`research-worker` on stream `RESEARCH_TASKS`, declared in
contracts/nats/consumers.json) with explicit acks: a task is acked only after its result was published, so a
worker that dies mid-task gets the task again. Protocol work lives in the official `nats-py` client (ADR-0022).

    python -m memeos_research.serve

Result envelope (contracts/events/v1/research_result.schema.json): `causation_id` = the task's `message_id`,
`idempotency_key` = `research-result:<message_id>`, and `code_version` / `dataset_ref` / `params` say what the
number was computed from.
"""
import asyncio
import json
import os
import signal
import time
import uuid

from .worker import handle

CODE_VERSION = os.environ.get("MEMEOS_VERSION", "0.2.0")
STREAM = "RESEARCH_TASKS"
DURABLE = "research-worker"


def result_envelope(task: dict, outcome: dict) -> dict:
    """Build the research.result.v1.<task_type> envelope for one finished task."""
    task_type = str(task.get("message_type", "")).rsplit(".", 1)[-1] or "unknown"
    status = outcome.get("status")
    result = outcome.get("result")
    error = None

    payload_result = None
    dataset_ref = None
    params = None
    if isinstance(result, dict):
        if result.get("error"):
            status = "error"
            error = str(result["error"])
        else:
            payload_result = {k: v for k, v in result.items() if k not in ("dataset_ref",)}
            dataset_ref = result.get("dataset_ref")
            params = {"max_gap_us": task.get("payload", {}).get("max_gap_us")}

    subject = f"research.result.v1.{task_type}"
    return {
        "message_id": str(uuid.uuid4()),
        "message_type": subject,
        "schema_version": 1,
        "correlation_id": task.get("correlation_id") or str(uuid.uuid4()),
        "causation_id": task.get("message_id"),
        "idempotency_key": f"research-result:{task.get('message_id')}",
        "deadline_us": None,
        "produced_at_us": int(time.time() * 1_000_000),
        "producer": "research-worker",
        "audit": {"actor_id": None, "actor_role": None, "request_id": task.get("correlation_id")},
        "payload": {
            "run_id": task.get("payload", {}).get("run_id"),
            "task_type": task_type,
            "status": status,
            "result": payload_result,
            "error": error,
            "code_version": CODE_VERSION,
            "dataset_ref": dataset_ref,
            "params": params,
        },
    }


async def run(nats_url: str) -> None:
    import nats
    import nats.errors

    nc = await nats.connect(nats_url)
    js = nc.jetstream()
    print(f"research-worker: connected to {nats_url}, consuming {STREAM}/{DURABLE}", flush=True)

    stop = asyncio.Event()

    def _stop(*_):
        stop.set()

    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        try:
            loop.add_signal_handler(sig, _stop)
        except NotImplementedError:  # pragma: no cover - Windows
            pass

    while not stop.is_set():
        try:
            sub = await js.pull_subscribe("research.task.v1.>", durable=DURABLE, stream=STREAM)
        except Exception as e:  # pragma: no cover - broker trouble
            print(f"research-worker: cannot bind consumer: {e}", flush=True)
            await asyncio.sleep(5)
            continue

        while not stop.is_set():
            try:
                batch = await sub.fetch(1, timeout=5)
            except nats.errors.TimeoutError:
                continue
            except Exception as e:  # pragma: no cover
                print(f"research-worker: fetch failed: {e}", flush=True)
                await asyncio.sleep(2)
                break

            for msg in batch:
                task = json.loads(msg.data.decode("utf-8") or "{}")
                outcome = handle(task)
                envelope = result_envelope(task, outcome)
                await js.publish(
                    envelope["message_type"],
                    json.dumps(envelope).encode("utf-8"),
                    headers={"Nats-Msg-Id": envelope["idempotency_key"]},
                )
                await msg.ack()
                print(
                    f"research-worker: {envelope['payload']['task_type']} -> {envelope['payload']['status']}",
                    flush=True,
                )

    await nc.drain()


def main() -> None:
    asyncio.run(run(os.environ.get("NATS_URL", "nats://nats:4222")))


if __name__ == "__main__":
    main()
