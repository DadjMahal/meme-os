"""Regenerates contracts/fixtures/fill_model_v1_vectors.json from the reference model.

Run only when introducing a NEW model version. Vectors of a released version are immutable.
"""
import json
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
from memeos_research.fillmodel_ref import FillConfig, MODEL_VERSION, Order, Snapshot, simulate_fill, to_wire  # noqa: E402

BASE = dict(max_quote_age_us=2_000_000, min_amount_in=1_000, max_price_impact_bps=300,
            on_impact_exceeded="reject", adverse_slippage_bps=50, network_fee_native=5_000,
            failure_rate_bps=0, seed=42)
SNAP = Snapshot(1_000_000_000, 500_000_000_000, 30, 10_000_000)
T = 10_500_000

CASES = [
    ("filled_basic", Order(1, 1_000_000, T), SNAP, {}),
    ("filled_odd_amount_fee_rounds_up", Order(2, 1_000_001, T), SNAP, {}),
    ("filled_no_adverse_buffer", Order(3, 7_777_777, T), SNAP, {"adverse_slippage_bps": 0}),
    ("no_route_no_snapshot", Order(4, 1_000_000, T), None, {}),
    ("no_route_empty_pool", Order(5, 1_000_000, T), Snapshot(0, 500, 30, 10_000_000), {}),
    ("rejected_stale_quote", Order(6, 1_000_000, 12_000_001), SNAP, {}),
    ("filled_quote_age_exactly_at_limit", Order(7, 1_000_000, 12_000_000), SNAP, {}),
    ("rejected_snapshot_from_future", Order(8, 1_000_000, 9_999_999), SNAP, {}),
    ("rejected_below_minimum", Order(9, 999, T), SNAP, {}),
    ("rejected_price_impact", Order(10, 100_000_000, T), SNAP, {}),
    ("partial_price_impact", Order(11, 100_000_000, T), SNAP, {"on_impact_exceeded": "partial"}),
    ("rejected_dust_output", Order(12, 1_000, T), Snapshot(10**15, 10, 30, 10_000_000), {}),
    ("failed_tx_deterministic", Order(13, 1_000_000, T), SNAP, {"failure_rate_bps": 10_000}),
    ("rejected_arithmetic_overflow", Order(14, 10**20, T), Snapshot(10**30, 10**30, 30, 10_000_000), {}),
    ("filled_tiny_pool_high_fee", Order(15, 50_000, T), Snapshot(9_000_000, 123_456_789, 100, 10_400_000),
     {"max_price_impact_bps": 100}),
    ("failure_draw_seed_7_fail_a", Order(27, 1_000_000, T), SNAP, {"failure_rate_bps": 2_500, "seed": 7}),
    ("failure_draw_seed_7_fail_b", Order(31, 1_000_000, T), SNAP, {"failure_rate_bps": 2_500, "seed": 7}),
    ("failure_draw_seed_7_pass", Order(16, 1_000_000, T), SNAP, {"failure_rate_bps": 2_500, "seed": 7}),
]

vectors = []
for name, order, snap, over in CASES:
    cfg = FillConfig(**{**BASE, **over})
    vectors.append({"name": name, "order": to_wire(order), "snapshot": to_wire(snap),
                    "config": to_wire(cfg), "expected": to_wire(simulate_fill(order, snap, cfg))})

out = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures/fill_model_v1_vectors.json"
out.parent.mkdir(parents=True, exist_ok=True)
out.write_text(json.dumps({"model_version": MODEL_VERSION, "generated_by": "services/research/tools/gen_fill_vectors.py",
                           "vectors": vectors}, indent=2) + "\n")
print(f"wrote {len(vectors)} vectors -> {out}")
