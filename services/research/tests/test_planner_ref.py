import json
import pathlib
import unittest

from memeos_research.planner_ref import circuit_open_until, plan
from tools.gen_planner_vectors import OUT, build

N = 1796601600


class PlannerRefTest(unittest.TestCase):
    def test_vectors_file_is_in_sync_with_reference(self):
        self.assertEqual(json.loads(OUT.read_text()), build())

    def test_every_branch_is_covered_by_vectors(self):
        cases = build()["cases"]
        reasons = {c["expected"].get("reason") for c in cases if c["expected"]["action"] == "skip"}
        self.assertEqual(reasons, {"disabled", "paused", "ai_paused", "circuit_open", "overlap", "not_due", "no_matching_trigger", "budget_runs", "budget_cost"})
        triggers = {c["expected"].get("trigger") for c in cases if c["expected"]["action"] == "run"}
        self.assertEqual(triggers, {"schedule", "agent_loop", "event", "manual"})

    def test_schedule_window_is_the_last_closed_one_and_idempotent(self):
        job = {"key": "j", "enabled": True, "executor": "python", "triggers": [{"type": "schedule", "every_s": 900}]}
        first = plan(job, {}, {"now_s": N + 1}, {"type": "tick"})
        again = plan(job, {}, {"now_s": N + 600}, {"type": "tick"})
        self.assertEqual((first["window_start_s"], first["window_end_s"]), (N - 900, N))
        self.assertEqual(first["dedupe_key"], again["dedupe_key"], "two ticks in one window must claim the same ledger row")
        self.assertLessEqual(first["window_end_s"], N + 1, "a window is analysed only after it has closed")

    def test_loop_dedupe_keys_never_collide_for_consecutive_runs(self):
        job = {"key": "a", "enabled": True, "executor": "ai_agent", "triggers": [{"type": "agent_loop", "min_interval_s": 900}]}
        seen, now, finished = set(), N + 7, None
        for _ in range(200):
            state = {} if finished is None else {"last_finished_at_s": finished}
            d = plan(job, state, {"now_s": now}, {"type": "tick"})
            self.assertEqual(d["action"], "run")
            self.assertNotIn(d["dedupe_key"], seen)
            seen.add(d["dedupe_key"])
            finished = now + 13
            now = finished + 900

    def test_backoff_growth_and_cap(self):
        job = {"key": "j"}
        delays = [circuit_open_until(job, {"consecutive_failures": f, "last_failure_at_s": 0}) for f in (2, 3, 4, 5, 9, 60)]
        self.assertEqual(delays, [None, 60, 120, 240, 3600, 3600])


if __name__ == "__main__":
    unittest.main()
