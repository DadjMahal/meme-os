"""Deterministic synthetic dataset -> contracts/fixtures/market_events_sample.jsonl.

One SOL-quoted pool, one-second reserve snapshots with a rising price, a "leader" wallet that
buys and later sells, plus noise swaps. Used by Rust/PHP/Python tests and for the first replay.
"""
import json
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
from memeos_research.contracts import MARKET_EVENT_SCHEMA_VERSION, derive_event_id  # noqa: E402

T0 = 1_796_000_000_000_000  # UTC microseconds
SEC = 1_000_000
LAG = 200_000
POOL, TOKEN = "pool:sample-1", "token:sample-1"


def event(n, etype, t_us, wallet=None, side=None, reserves=None, quantity=None, quote_amount=None):
    return {
        "schema_version": MARKET_EVENT_SCHEMA_VERSION,
        "event_id": derive_event_id("solana", "synthetic", str(n), 0),
        "source_id": "synthetic", "source_event_id": str(n), "revision": 0, "supersedes_event_id": None,
        "event_type": etype, "finality": "finalized", "chain_id": "solana",
        "chain_position": {"slot": 300_000_000 + n, "block_number": None, "tx_hash": None,
                           "instruction_index": None, "log_index": None},
        "event_time_us": T0 + t_us, "observed_at_us": T0 + t_us + LAG, "processed_at_us": T0 + t_us + LAG + 3_000,
        "asset_id": TOKEN, "pool_id": POOL, "wallet_id": wallet, "side": side,
        "quantity": quantity, "quote_amount": quote_amount, "fee": None, "price": None,
        "liquidity_snapshot": None if reserves is None else
        {"reserve_base": str(reserves[0]), "reserve_quote": str(reserves[1]), "fee_bps": 30},
        "quality_flags": [], "payload_ref": None,
    }


rows = []
for s in range(120):
    base = 1_000_000_000_000_000 - s * 4_000_000_000_000
    quote = 1_000_000_000_000 + s * 8_000_000_000
    rows.append(event(s, "pool_snapshot", s * SEC, reserves=(base, quote)))
rows.append(event(1000, "swap", 5 * SEC + SEC // 2, "wallet:leader", "buy", quote_amount="5000000000"))
rows.append(event(1001, "swap", 20 * SEC + SEC // 4, "wallet:noise-1", "buy", quote_amount="700000000"))
rows.append(event(1002, "swap", 61 * SEC + SEC // 3, "wallet:noise-2", "sell", quantity="900000000000"))
rows.append(event(1003, "swap", 90 * SEC + SEC // 2, "wallet:leader", "sell", quantity="4900000000000"))
rows.sort(key=lambda r: (r["observed_at_us"], r["event_id"]))

out = pathlib.Path(__file__).resolve().parents[3] / "contracts/fixtures/market_events_sample.jsonl"
out.write_text("".join(json.dumps(r, separators=(",", ":")) + "\n" for r in rows))
print(f"wrote {len(rows)} events -> {out}")
