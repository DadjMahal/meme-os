"""D-013: `data.coverage` reads a dataset by reference, and a gap is scored the same way twice."""
import json
import os
import pathlib
import tempfile
import unittest

from memeos_research.coverage import pool_coverage
from memeos_research.dataset import ALLOWED_ROOTS, DatasetError, load_events, resolve
from memeos_research.worker import handle

REPO = pathlib.Path(__file__).resolve().parents[3]
SAMPLE = "contracts/fixtures/market_events_sample.jsonl"


class DatasetRefTest(unittest.TestCase):
    def test_the_reference_resolves_inside_the_allowed_roots(self):
        path = resolve(SAMPLE)
        self.assertTrue(path.endswith(SAMPLE))

    def test_a_traversal_is_refused(self):
        for bad in ("../../etc/passwd", "/etc/passwd", "contracts/../../etc/passwd", ""):
            with self.assertRaises(DatasetError):
                resolve(bad)

    def test_a_reference_outside_the_roots_is_refused(self):
        with self.assertRaises(DatasetError):
            resolve("apps/web/.env")

    def test_a_missing_dataset_is_refused_not_created(self):
        with self.assertRaises(DatasetError):
            resolve("contracts/fixtures/nope.jsonl")

    def test_the_sample_dataset_loads(self):
        events = load_events(SAMPLE)
        self.assertEqual(len(events), 124)
        self.assertTrue(all("event_id" in e for e in events))

    def test_a_broken_line_names_the_line(self):
        with tempfile.NamedTemporaryFile("w", suffix=".jsonl", delete=False, dir=REPO / "contracts/fixtures") as fh:
            fh.write('{"ok": 1}\n')
            fh.write("not json\n")
            broken = fh.name
        try:
            with self.assertRaises(DatasetError) as ctx:
                load_events("contracts/fixtures/" + os.path.basename(broken))
            self.assertIn("line 2", str(ctx.exception))
        finally:
            os.unlink(broken)

    def test_an_empty_dataset_is_refused(self):
        with tempfile.NamedTemporaryFile("w", suffix=".jsonl", delete=False, dir=REPO / "contracts/fixtures") as fh:
            empty = fh.name
        try:
            with self.assertRaises(DatasetError):
                load_events("contracts/fixtures/" + os.path.basename(empty))
        finally:
            os.unlink(empty)


class CoverageByReferenceTest(unittest.TestCase):
    def test_the_worker_reads_the_dataset_it_was_given(self):
        out = handle({"message_type": "research.task.v1.data_coverage", "payload": {"dataset_ref": SAMPLE, "max_gap_us": 60_000_000}})
        self.assertEqual(out["status"], "ok")
        self.assertEqual(out["result"]["dataset_ref"], SAMPLE)
        self.assertEqual(out["result"]["events"], 124)
        self.assertIn("pool:sample-1", out["result"]["pools"])

    def test_a_pool_with_a_known_gap_is_scored_exactly(self):
        # Two snapshots 10 s apart with max_gap 5 s: 5 s of the 10 s span is lost -> 5000 bps.
        rows = [
            {"pool_id": "p", "event_type": "pool_snapshot", "finality": "finalized", "event_time_us": 0, "observed_at_us": 100},
            {"pool_id": "p", "event_type": "pool_snapshot", "finality": "finalized", "event_time_us": 10_000_000, "observed_at_us": 10_000_100},
        ]
        with tempfile.NamedTemporaryFile("w", suffix=".jsonl", delete=False, dir=REPO / "contracts/fixtures") as fh:
            for row in rows:
                fh.write(json.dumps(row) + "\n")
            ref = "contracts/fixtures/" + os.path.basename(fh.name)
        try:
            out = handle({"message_type": "research.task.v1.data_coverage", "payload": {"dataset_ref": ref, "max_gap_us": 5_000_000}})
            pool = out["result"]["pools"]["p"]
            # The independent expectation: the same arithmetic, written out by hand.
            self.assertEqual(pool["coverage_bps"], (10_000_000 - (10_000_000 - 5_000_000)) * 10000 // 10_000_000)
            self.assertEqual(pool["coverage_bps"], 5000)
            self.assertEqual(pool["replay_grade"], "gapped")
            self.assertEqual(pool["gaps"], [[100, 10_000_100]])
        finally:
            os.unlink(REPO / ref)

    def test_a_refused_reference_comes_back_as_an_error_in_the_result(self):
        out = handle({"message_type": "research.task.v1.data_coverage", "payload": {"dataset_ref": "../../etc/passwd"}})
        self.assertIn("refused", out["result"]["error"])
        self.assertEqual(out["result"]["pools"], {})

    def test_the_result_does_not_depend_on_the_dataset_path(self):
        direct = pool_coverage(load_events(SAMPLE), 60_000_000)
        via_ref = handle({"message_type": "research.task.v1.data_coverage", "payload": {"dataset_ref": SAMPLE, "max_gap_us": 60_000_000}})["result"]["pools"]
        self.assertEqual(direct, via_ref)


class ResultEnvelopeTest(unittest.TestCase):
    """The worker's answer is a research.result.v1 envelope (contracts/events/v1/research_result.schema.json)."""

    TASK = {
        "message_id": "1f0a2c34-0000-4000-8000-000000000001",
        "message_type": "research.task.v1.data_coverage",
        "correlation_id": "corr-1",
        "payload": {"run_id": "7a000000-0000-4000-8000-000000000003", "dataset_ref": SAMPLE, "max_gap_us": 60_000_000},
    }

    def test_the_envelope_causally_points_back_at_the_task(self):
        from memeos_research.serve import result_envelope

        env = result_envelope(self.TASK, handle(self.TASK))
        self.assertEqual(env["causation_id"], self.TASK["message_id"])
        self.assertEqual(env["idempotency_key"], "research-result:" + self.TASK["message_id"])
        self.assertEqual(env["message_type"], "research.result.v1.data_coverage")
        self.assertEqual(env["correlation_id"], "corr-1")

    def test_the_payload_says_what_the_number_came_from(self):
        from memeos_research.serve import result_envelope

        payload = result_envelope(self.TASK, handle(self.TASK))["payload"]
        for key in ("run_id", "task_type", "status", "result", "error", "code_version", "dataset_ref", "params"):
            self.assertIn(key, payload, f"research_result requires {key}")
        self.assertEqual(payload["status"], "ok")
        self.assertEqual(payload["dataset_ref"], SAMPLE)
        self.assertEqual(payload["params"], {"max_gap_us": 60_000_000})
        self.assertIn("pool:sample-1", payload["result"]["pools"])
        self.assertIsNone(payload["error"])

    def test_a_refused_dataset_becomes_an_error_result_not_a_crash(self):
        from memeos_research.serve import result_envelope

        task = dict(self.TASK)
        task["payload"] = {"run_id": "r-1", "dataset_ref": "../../etc/passwd"}
        payload = result_envelope(task, handle(task))["payload"]
        self.assertEqual(payload["status"], "error")
        self.assertIn("refused", payload["error"])
        self.assertIsNone(payload["result"])
