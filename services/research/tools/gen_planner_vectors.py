"""Generates contracts/fixtures/analytics_planner_vectors.json from the Python reference planner.

    python tools/gen_planner_vectors.py

Released vectors are not edited by hand; a behaviour change = new vectors + PHP + Python in ONE change.
"""
import copy
import json
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
from memeos_research.planner_ref import plan  # noqa: E402

OUT = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures/analytics_planner_vectors.json"
TICK = {"type": "tick"}
SCHED = {"key": "data.coverage", "enabled": True, "executor": "python", "triggers": [{"type": "schedule", "every_s": 900, "offset_s": 0}]}
DAILY = {"key": "sim.calibration_check", "enabled": True, "executor": "python", "triggers": [{"type": "schedule", "every_s": 86400, "offset_s": 10800}]}
AGENT = {"key": "agent.market_analyst", "enabled": True, "executor": "ai_agent",
         "triggers": [{"type": "agent_loop", "min_interval_s": 900}, {"type": "schedule", "every_s": 86400, "offset_s": 21600}],
         "budget": {"max_runs_per_day": 96, "max_cost_micro_usd_per_day": 2000000}}
EVENT = {"key": "token.risk_refresh", "enabled": True, "executor": "python",
         "triggers": [{"type": "schedule", "every_s": 600, "offset_s": 0}, {"type": "event", "subject": "market.events.v1.token_created", "debounce_s": 30}]}
NOW = 1796601600  # 2026-12-07T00:00:00Z, a multiple of 86400


def mk(job, **over):
    j = copy.deepcopy(job)
    j.update(over)
    return j


CASES = [
    ("disabled job never runs", mk(SCHED, enabled=False), {}, {"now_s": NOW}, TICK),
    ("operator pause wins over a due schedule", SCHED, {"paused": True}, {"now_s": NOW}, TICK),
    ("first run: last closed window", SCHED, {}, {"now_s": NOW + 5}, TICK),
    ("already ran this window", SCHED, {"last_window_start_s": {"0": NOW - 900}}, {"now_s": NOW + 899}, TICK),
    ("next window becomes due exactly at the boundary", SCHED, {"last_window_start_s": {"0": NOW - 900}}, {"now_s": NOW + 900}, TICK),
    ("catchup=latest skips missed windows and counts them", SCHED, {"last_window_start_s": {"0": NOW - 900 * 11}}, {"now_s": NOW + 10}, TICK),
    ("catchup=all replays oldest first", mk(SCHED, catchup="all"), {"last_window_start_s": {"0": NOW - 900 * 11}}, {"now_s": NOW + 10}, TICK),
    ("overlap: previous run still active", SCHED, {"running": 1}, {"now_s": NOW + 5}, TICK),
    ("max_concurrency 2 allows a second run", mk(SCHED, max_concurrency=2), {"running": 1}, {"now_s": NOW + 5}, TICK),
    ("offset schedule: before today's offset the newest closed window is yesterday's", DAILY, {}, {"now_s": NOW + 10799}, TICK),
    ("offset schedule: at the offset the window that just closed is due", DAILY, {"last_window_start_s": {"0": NOW + 10800 - 2 * 86400}}, {"now_s": NOW + 10800}, TICK),
    ("circuit open after 3 failures (60 s)", SCHED, {"consecutive_failures": 3, "last_failure_at_s": NOW}, {"now_s": NOW + 59}, TICK),
    ("circuit half-open after backoff", SCHED, {"consecutive_failures": 3, "last_failure_at_s": NOW}, {"now_s": NOW + 60}, TICK),
    ("backoff doubles per extra failure", SCHED, {"consecutive_failures": 5, "last_failure_at_s": NOW}, {"now_s": NOW + 239}, TICK),
    ("backoff is capped at backoff_max_s", SCHED, {"consecutive_failures": 40, "last_failure_at_s": NOW}, {"now_s": NOW + 3600}, TICK),
    ("manual run bypasses the circuit", SCHED, {"consecutive_failures": 9, "last_failure_at_s": NOW}, {"now_s": NOW + 1}, {"type": "manual", "request_id": "req-1"}),
    ("manual run does not bypass pause", SCHED, {"paused": True}, {"now_s": NOW}, {"type": "manual", "request_id": "req-2"}),
    ("manual run does not bypass overlap", SCHED, {"running": 1}, {"now_s": NOW}, {"type": "manual", "request_id": "req-3"}),
    ("agent loop: first run", AGENT, {}, {"now_s": NOW + 100}, TICK),
    ("agent loop: waits min_interval after the previous finish", AGENT, {"last_finished_at_s": NOW, "last_window_start_s": {"1": NOW - 86400 + 21600 - 86400}}, {"now_s": NOW + 899}, TICK),
    ("agent loop: due again", AGENT, {"last_finished_at_s": NOW, "last_window_start_s": {"1": NOW - 86400 + 21600 - 86400}}, {"now_s": NOW + 900}, TICK),
    ("agent loop not due but the daily schedule of the same job is", AGENT, {"last_finished_at_s": NOW + 21500, "last_window_start_s": {"1": NOW + 21600 - 2 * 86400}}, {"now_s": NOW + 21600}, TICK),
    ("AI kill switch stops agents", AGENT, {}, {"now_s": NOW, "ai_paused": True}, TICK),
    ("AI kill switch does not stop deterministic jobs", SCHED, {}, {"now_s": NOW + 5, "ai_paused": True}, TICK),
    ("budget: run cap reached", AGENT, {}, {"now_s": NOW, "runs_today": 96}, TICK),
    ("budget: cost cap reached", AGENT, {}, {"now_s": NOW, "runs_today": 3, "cost_micro_usd_today": 2000000}, TICK),
    ("budget is checked only when something is due", AGENT, {"last_finished_at_s": NOW, "last_window_start_s": {"1": NOW + 21600 - 86400}}, {"now_s": NOW + 10, "runs_today": 96}, TICK),
    ("manual run is still budget-gated", AGENT, {}, {"now_s": NOW, "runs_today": 96}, {"type": "manual", "request_id": "req-4"}),
    ("event trigger: coalesced into a debounce bucket", EVENT, {"last_window_start_s": {"0": NOW}}, {"now_s": NOW + 47}, {"type": "event", "subject": "market.events.v1.token_created"}),
    ("event trigger: sub-subject matches", EVENT, {}, {"now_s": NOW + 61}, {"type": "event", "subject": "market.events.v1.token_created.solana"}),
    ("event trigger: prefix without a dot does not match", EVENT, {}, {"now_s": NOW + 61}, {"type": "event", "subject": "market.events.v1.token_created_x"}),
    ("event for a job without event triggers", SCHED, {}, {"now_s": NOW}, {"type": "event", "subject": "market.events.v1.swap"}),
    ("tick ignores event triggers", EVENT, {"last_window_start_s": {"0": NOW - 600}}, {"now_s": NOW + 5}, TICK),
]


def build() -> dict:
    return {"_comment": "Generated by services/research/tools/gen_planner_vectors.py. Do not edit by hand.", "version": 1,
            "cases": [{"name": n, "job": j, "state": s, "ctx": c, "cause": k, "expected": plan(j, s, c, k)} for (n, j, s, c, k) in CASES]}


if __name__ == "__main__":
    OUT.write_text(json.dumps(build(), indent=1) + "\n", encoding="utf-8")
    print(f"wrote {len(CASES)} planner vectors to {OUT}")
