import json
import pathlib
import unittest

from memeos_research.fillmodel_ref import (
    FillConfig, Order, Outcome, Snapshot, cpmm_quote, failure_draw_bps, from_wire,
    max_amount_in_for_impact, simulate_fill, to_wire,
)

CFG = FillConfig(max_quote_age_us=2_000_000, min_amount_in=1_000, max_price_impact_bps=300,
                 on_impact_exceeded="reject", adverse_slippage_bps=50, network_fee_native=5_000,
                 failure_rate_bps=0, seed=42)
SNAP = Snapshot(reserve_in=1_000_000_000, reserve_out=500_000_000_000, fee_bps=30, snapshot_ts_us=10_000_000)


def cfg(**kw):
    return FillConfig(**{**CFG.__dict__, **kw})


class FillModelTest(unittest.TestCase):
    def test_quote_rounding_is_conservative(self):
        fee, in_net, out, impact = cpmm_quote(1_000_000_000, 500_000_000_000, 30, 1_000_001)
        self.assertEqual(fee, 3_001)                      # ceil(1000001*30/10000)
        self.assertEqual(in_net, 997_000)
        self.assertEqual(out, 997_000 * 500_000_000_000 // (1_000_000_000 + 997_000))
        self.assertEqual(impact, 10)                      # ceil(9.96 bps)

    def test_filled(self):
        o = simulate_fill(Order(1, 1_000_000, 10_500_000), SNAP, CFG)
        self.assertEqual(o.status, "filled")
        self.assertEqual(o.amount_in_used, 1_000_000)
        self.assertEqual(o.network_fee_native, 5_000)
        self.assertEqual(o.quote_age_us, 500_000)
        self.assertGreater(o.adverse_buffer_out, 0)

    def test_constant_product_never_decreases(self):
        for amt in (1_000, 12_345, 9_999_999, 250_000_000):
            fee, in_net, out, _ = cpmm_quote(SNAP.reserve_in, SNAP.reserve_out, SNAP.fee_bps, amt)
            k0 = SNAP.reserve_in * SNAP.reserve_out
            k1 = (SNAP.reserve_in + in_net) * (SNAP.reserve_out - out)
            self.assertGreaterEqual(k1, k0)

    def test_no_route_and_empty_pool(self):
        self.assertEqual(simulate_fill(Order(1, 1_000_000, 10_500_000), None, CFG).status, "no_route")
        empty = Snapshot(0, 5, 30, 10_000_000)
        self.assertEqual(simulate_fill(Order(1, 1_000_000, 10_500_000), empty, CFG).reject_reason, "empty_pool")

    def test_stale_quote_and_lookahead_guard(self):
        self.assertEqual(simulate_fill(Order(1, 1_000_000, 12_000_001), SNAP, CFG).reject_reason, "stale_quote")
        self.assertEqual(simulate_fill(Order(1, 1_000_000, 12_000_000), SNAP, CFG).status, "filled")
        self.assertEqual(simulate_fill(Order(1, 1_000_000, 9_999_999), SNAP, CFG).reject_reason, "snapshot_from_future")

    def test_below_minimum_is_not_rounded_up(self):
        o = simulate_fill(Order(1, 999, 10_500_000), SNAP, CFG)
        self.assertEqual((o.status, o.reject_reason, o.network_fee_native), ("rejected", "below_minimum", 0))

    def test_price_impact_reject_and_partial(self):
        big = Order(1, 100_000_000, 10_500_000)              # ~9% of the pool
        r = simulate_fill(big, SNAP, CFG)
        self.assertEqual((r.status, r.reject_reason), ("rejected", "price_impact"))
        self.assertGreater(r.price_impact_bps, 300)
        p = simulate_fill(big, SNAP, cfg(on_impact_exceeded="partial"))
        self.assertEqual(p.status, "partial")
        self.assertLess(p.amount_in_used, big.amount_in)
        self.assertLessEqual(p.price_impact_bps, 300)
        self.assertEqual(p.amount_in_used, max_amount_in_for_impact(SNAP.reserve_in, SNAP.fee_bps, 300))

    def test_failure_is_deterministic_and_burns_network_fee(self):
        c = cfg(failure_rate_bps=5_000)
        outs = [simulate_fill(Order(i, 1_000_000, 10_500_000), SNAP, c) for i in range(200)]
        again = [simulate_fill(Order(i, 1_000_000, 10_500_000), SNAP, c) for i in range(200)]
        self.assertEqual(outs, again)
        failed = [o for o in outs if o.status == "failed"]
        self.assertTrue(60 < len(failed) < 140)
        self.assertTrue(all(o.amount_out == 0 and o.network_fee_native == 5_000 for o in failed))
        self.assertEqual(failure_draw_bps(42, 7), failure_draw_bps(42, 7))

    def test_overflow_is_reported_not_wrapped(self):
        huge = Snapshot(10**30, 10**30, 30, 10_000_000)
        o = simulate_fill(Order(1, 10**20, 10_500_000), huge, CFG)
        self.assertEqual(o.reject_reason, "arithmetic_overflow")

    def test_shared_vectors_match(self):
        path = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures/fill_model_v1_vectors.json"
        doc = json.loads(path.read_text())
        self.assertGreaterEqual(len(doc["vectors"]), 10)
        for v in doc["vectors"]:
            got = simulate_fill(from_wire(Order, v["order"]), from_wire(Snapshot, v["snapshot"]),
                                from_wire(FillConfig, v["config"]))
            self.assertEqual(to_wire(got), v["expected"], v["name"])


if __name__ == "__main__":
    unittest.main()
