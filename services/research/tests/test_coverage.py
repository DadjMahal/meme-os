import json
import pathlib
import unittest

from memeos_research.coverage import percentile_nearest_rank, pool_coverage
from memeos_research.worker import handle

FIX = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures"


def ev(pool, t, kind="pool_snapshot", delay=200, finality="finalized"):
    return {"pool_id": pool, "event_type": kind, "finality": finality, "event_time_us": t, "observed_at_us": t + delay}


class CoverageTest(unittest.TestCase):
    def test_no_gaps_is_full_coverage(self):
        r = pool_coverage([ev("p", t) for t in range(0, 10_000_000, 1_000_000)], max_gap_us=1_000_000)["p"]
        self.assertEqual((r["coverage_bps"], r["gaps"], r["replay_grade"]), (10000, [], "exact"))

    def test_gap_is_reported_and_only_excess_is_lost(self):
        events = [ev("p", 0), ev("p", 1_000_000), ev("p", 6_000_000), ev("p", 10_000_000)]
        r = pool_coverage(events, max_gap_us=2_000_000)["p"]
        self.assertEqual(r["gaps"], [[1_000_200, 6_000_200], [6_000_200, 10_000_200]])
        self.assertEqual(r["coverage_bps"], (10_000_000 - 3_000_000 - 2_000_000) * 10000 // 10_000_000)
        self.assertEqual(r["replay_grade"], "gapped")

    def test_unknown_is_none_not_zero(self):
        r = pool_coverage([ev("p", 0), ev("p", 5, kind="swap")], max_gap_us=10)["p"]
        self.assertIsNone(r["coverage_bps"])
        self.assertIsNone(r["replay_grade"])
        self.assertEqual(r["events"], 2)

    def test_orphaned_events_and_poolless_events_are_ignored(self):
        events = [ev("p", 0), ev("p", 10), ev("p", 500, finality="orphaned"), ev(None, 3)]
        self.assertEqual(pool_coverage(events, max_gap_us=100)["p"]["snapshots"], 2)

    def test_percentile_nearest_rank(self):
        v = list(range(1, 101))
        self.assertEqual((percentile_nearest_rank(v, 50), percentile_nearest_rank(v, 95), percentile_nearest_rank([7], 95)), (50, 95, 7))
        self.assertIsNone(percentile_nearest_rank([], 50))

    def test_result_does_not_depend_on_input_order(self):
        events = [ev("a", t, delay=t % 7) for t in range(0, 50, 5)] + [ev("b", t) for t in range(0, 90, 30)]
        self.assertEqual(pool_coverage(events, 6), pool_coverage(list(reversed(events)), 6))

    def test_sample_dataset_through_the_worker_contract(self):
        rows = [json.loads(line) for line in (FIX / "market_events_sample.jsonl").read_text().splitlines() if line.strip()]
        out = handle({"message_type": "research.task.v1.data_coverage", "payload": {"events": rows, "max_gap_us": 60_000_000}})
        self.assertEqual(out["status"], "ok")
        pools = out["result"]["pools"]
        self.assertTrue(pools)
        for p in pools.values():
            self.assertTrue(p["coverage_bps"] is None or 0 <= p["coverage_bps"] <= 10000)
            self.assertGreaterEqual(p["latency_us"]["p95"], p["latency_us"]["p50"])


if __name__ == "__main__":
    unittest.main()
