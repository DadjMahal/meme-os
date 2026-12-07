"""Reference implementation of the analytics run planner (ADR-0010). PURE: no clock, no I/O.

"Should job J start a run right now, and for which window?" is answered here and nowhere else.
The PHP implementation (apps/web/app/Domain/Analytics/RunPlanner.php) must produce byte-identical decisions on
contracts/fixtures/analytics_planner_vectors.json - same pattern as the fill model.

All times are integer UNIX seconds, UTC. Check order is part of the contract:
  disabled -> paused -> ai_paused -> circuit_open (not for manual) -> overlap -> due? -> budget -> run
"""
from typing import Optional

DEFAULTS = {"max_concurrency": 1, "catchup": "latest", "failure_threshold": 3, "backoff_base_s": 60, "backoff_max_s": 3600}


def _skip(reason: str) -> dict:
    return {"action": "skip", "reason": reason}


def _run(job: dict, trigger: str, index: Optional[int], start: int, end: int, discriminator, missed: int = 0) -> dict:
    idx = "-" if index is None else str(index)
    return {"action": "run", "trigger": trigger, "window_start_s": start, "window_end_s": end,
            "dedupe_key": f"{job['key']}:{trigger}:{idx}:{discriminator}", "missed_windows": missed}


def circuit_open_until(job: dict, state: dict) -> Optional[int]:
    threshold = job.get("failure_threshold", DEFAULTS["failure_threshold"])
    failures = state.get("consecutive_failures", 0)
    if failures < threshold or state.get("last_failure_at_s") is None:
        return None
    exp = min(failures - threshold, 20)
    delay = min(job.get("backoff_max_s", DEFAULTS["backoff_max_s"]), job.get("backoff_base_s", DEFAULTS["backoff_base_s"]) * (2 ** exp))
    return state["last_failure_at_s"] + delay


def subject_matches(pattern: str, subject: str) -> bool:
    return subject == pattern or subject.startswith(pattern + ".")


def _due(job: dict, state: dict, now: int, cause: dict) -> Optional[dict]:
    triggers = job.get("triggers", [])
    if cause["type"] == "manual":
        return _run(job, "manual", None, now, now, cause["request_id"])
    if cause["type"] == "event":
        for i, t in enumerate(triggers):
            if t["type"] == "event" and subject_matches(t["subject"], cause["subject"]):
                bucket = now // t["debounce_s"] * t["debounce_s"]
                return _run(job, "event", i, bucket, bucket + t["debounce_s"], bucket)
        return None
    for i, t in enumerate(triggers):  # cause = tick
        if t["type"] == "schedule":
            every, offset = t["every_s"], t.get("offset_s", 0)
            if now < offset:
                continue
            newest = (now - offset) // every * every + offset - every  # last CLOSED window
            last = state.get("last_window_start_s", {}).get(str(i))
            if last is not None and last >= newest:
                continue
            missed = 0 if last is None else (newest - last) // every - 1
            start = newest
            if last is not None and job.get("catchup", DEFAULTS["catchup"]) == "all":
                start = last + every  # oldest first, one window per tick
            return _run(job, "schedule", i, start, start + every, start, missed)
        if t["type"] == "agent_loop":
            gap, finished = t["min_interval_s"], state.get("last_finished_at_s")
            if finished is not None and now < finished + gap:
                continue
            return _run(job, "agent_loop", i, finished if finished is not None else now - gap, now, now // gap)
    return None


def plan(job: dict, state: dict, ctx: dict, cause: dict) -> dict:
    now = ctx["now_s"]
    if not job.get("enabled", False):
        return _skip("disabled")
    if state.get("paused", False):
        return _skip("paused")
    if job["executor"] == "ai_agent" and ctx.get("ai_paused", False):
        return _skip("ai_paused")
    if cause["type"] != "manual":
        until = circuit_open_until(job, state)
        if until is not None and now < until:
            return _skip("circuit_open")
    if state.get("running", 0) >= job.get("max_concurrency", DEFAULTS["max_concurrency"]):
        return _skip("overlap")
    decision = _due(job, state, now, cause)
    if decision is None:
        return _skip("no_matching_trigger" if cause["type"] == "event" else "not_due")
    budget = job.get("budget")
    if budget:
        if ctx.get("runs_today", 0) >= budget["max_runs_per_day"]:
            return _skip("budget_runs")
        if ctx.get("cost_micro_usd_today", 0) >= budget["max_cost_micro_usd_per_day"]:
            return _skip("budget_cost")
    return decision
