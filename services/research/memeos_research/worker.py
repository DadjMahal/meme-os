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


@task("wallet_scores")
def wallet_score_recompute(payload: dict) -> dict:
    """`wallet.score_recompute` (D-020): FIFO P&L, win rate, median hold, trades, copyability -> `an_*`."""
    from . import baseline, store

    events = store.load_events()
    metrics = baseline.wallet_metrics(events)
    rows = []
    for wallet, m in metrics.items():
        for metric, value, scale in (
            ("realized_pnl_quote", m["realized_pnl_quote"], "quote_lamports"),
            ("win_rate_bps", m["win_rate_bps"], "bps"),
            ("median_hold_s", m["median_hold_s"], "seconds"),
            ("trades", m["trades"], "count"),
        ):
            rows.append({
                "subject_type": "wallet", "subject_id": wallet, "metric": metric, "value": value,
                "scale": scale, "window_start_s": 0, "window_end_s": int(payload.get("window_end_s") or 0),
                "components": m["components"],
            })
    written = store.write_metrics(rows)

    scores = []
    for wallet, m in metrics.items():
        for score, value in (("copyability", m["copyability"]), ("confidence", m["confidence"])):
            scores.append({
                "subject_type": "wallet", "subject_id": wallet, "score": score, "value": value,
                "components": m["components"],
            })
    written += store.write_scores(scores)

    return {"wallets": len(metrics), "rows_written": written, "score_version": baseline.SCORE_VERSION}


@task("token_scores")
def token_risk_refresh(payload: dict) -> dict:
    """`token.risk_refresh` (D-024): Safety / Momentum / Quality per token -> `an_scores`."""
    from . import baseline, store

    events = store.load_events()
    scores = baseline.token_scores(events)
    rows = []
    for token, s in scores.items():
        for score in ("safety", "momentum", "quality"):
            rows.append({
                "subject_type": "token", "subject_id": token, "score": score, "value": s[score],
                "components": s["components"],
            })
    written = store.write_scores(rows)

    alerts = store.write_alerts(baseline.liquidity_drop_alerts(events))

    return {"tokens": len(scores), "rows_written": written, "alerts": alerts, "score_version": baseline.SCORE_VERSION}


@task("fraud_graph")
def fraud_graph_refresh(payload: dict) -> dict:
    """`fraud.graph_refresh` (D-026): connected components of the wallet graph -> `an_clusters`."""
    from . import baseline, store

    events = store.load_events()
    clusters = baseline.wallet_clusters(events)

    # The example token of a cluster is the one its members bought most often.
    buys: dict = {}
    for e in events:
        if e.get("event_type") == "swap" and str(e.get("side") or "") == "buy" and e.get("wallet_ref"):
            buys.setdefault(str(e["asset_ref"]), set()).add(str(e["wallet_ref"]))
    for cluster in clusters:
        members = set(cluster["wallets"])
        best = None
        for token, buyers in sorted(buys.items()):
            overlap = len(members & buyers)
            if best is None or overlap > best[1]:
                best = (token, overlap)
        cluster["example_token_id"] = best[0] if best and best[1] else None

    written = store.write_clusters(clusters)
    return {"clusters": len(clusters), "rows_written": written, "score_version": baseline.SCORE_VERSION}


def handle(envelope: dict) -> dict:
    # `research.task.v1.wallet.score_recompute` -> `wallet.score_recompute`: the whole suffix after the
    # stream prefix is the task type, because job keys contain dots (wallet.score_recompute).
    message_type = str(envelope["message_type"])
    task_type = message_type.split(".v1.", 1)[1] if ".v1." in message_type else message_type.rsplit(".", 1)[-1]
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
