import json
import pathlib
import unittest

from memeos_research.contracts import derive_event_id
from memeos_research.fillmodel_ref import failure_draw_bps, splitmix64

FIX = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures"


class ContractsTest(unittest.TestCase):
    def test_constants_shared_with_rust(self):
        # Mirrors: meme-contracts::tests::event_id_is_stable..., sim-core::fill::tests::splitmix_known_value
        self.assertEqual(derive_event_id("solana", "synthetic", "1", 0), "1a6f90862be5cc785b7a865e1c937ca5ff1adf0076a3c8fe5f15643d7041bc45")
        self.assertEqual(splitmix64(0), 16294208416658607535)
        self.assertEqual(failure_draw_bps(42, 7), 3404)

    def test_sample_events_are_point_in_time_consistent(self):
        rows = [json.loads(line) for line in (FIX / "market_events_sample.jsonl").read_text().splitlines() if line.strip()]
        self.assertGreater(len(rows), 10)
        ids = set()
        for r in rows:
            self.assertEqual(r["event_id"], derive_event_id(r["chain_id"], r["source_id"], r["source_event_id"], r["revision"]))
            self.assertLessEqual(r["event_time_us"], r["observed_at_us"])
            self.assertLessEqual(r["observed_at_us"], r["processed_at_us"])
            for k in ("quantity", "quote_amount", "fee"):
                self.assertTrue(r[k] is None or isinstance(r[k], str), "amounts are decimal strings")
            ids.add(r["event_id"])
        self.assertEqual(len(ids), len(rows))

    def test_schema_required_fields_present_in_fixture(self):
        schema = json.loads((FIX.parent / "events/v1/market_event.schema.json").read_text())
        row = json.loads((FIX / "market_events_sample.jsonl").read_text().splitlines()[0])
        self.assertEqual(sorted(schema["required"]), sorted(row.keys()))
        self.assertEqual(sorted(schema["properties"].keys()), sorted(row.keys()))


if __name__ == "__main__":
    unittest.main()
