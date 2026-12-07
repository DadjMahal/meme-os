"""Reference implementation of fill model `cpmm-v1` (spec section 8).

This file is the *executable specification* of the paper-fill math. The Rust engine
(`services/rust/crates/sim-core/src/fill.rs`) must produce byte-identical outcomes for the
shared vectors in `contracts/fixtures/fill_model_v1_vectors.json`.

Rules (ADR-0006):
  * integers only (token base units); no floats anywhere in money math;
  * every rounding direction is explicit and conservative (against us);
  * arithmetic is bounded to u128 so Python and Rust agree on overflow behaviour;
  * no wall clock, no global RNG: the failure draw is a pure function of (seed, order_seq).

Any change to behaviour => new model version (cpmm-v2), never an in-place edit (spec 8.4).
"""
from __future__ import annotations

from dataclasses import dataclass, asdict
from typing import Optional

MODEL_VERSION = "cpmm-v1"
BPS = 10_000
U128_MAX = (1 << 128) - 1
_M64 = (1 << 64) - 1


class Overflow(Exception):
    pass


def _mul(a: int, b: int) -> int:
    r = a * b
    if r > U128_MAX:
        raise Overflow()
    return r


def _add(a: int, b: int) -> int:
    r = a + b
    if r > U128_MAX:
        raise Overflow()
    return r


def _ceil_div(a: int, b: int) -> int:
    return a // b + (1 if a % b else 0)


def splitmix64(x: int) -> int:
    x = (x + 0x9E3779B97F4A7C15) & _M64
    z = x
    z = ((z ^ (z >> 30)) * 0xBF58476D1CE4E5B9) & _M64
    z = ((z ^ (z >> 27)) * 0x94D049BB133111EB) & _M64
    return z ^ (z >> 31)


def failure_draw_bps(seed: int, order_seq: int) -> int:
    """Deterministic draw in [0, 10000)."""
    return splitmix64((seed & _M64) ^ splitmix64(order_seq & _M64)) % BPS


@dataclass(frozen=True)
class Order:
    order_seq: int          # unique, monotonically increasing inside a run
    amount_in: int          # base units of the input asset
    arrival_ts_us: int      # T6-side "simulated arrival" (UTC microseconds)


@dataclass(frozen=True)
class Snapshot:
    """Pool state oriented for the order direction (in -> out)."""
    reserve_in: int
    reserve_out: int
    fee_bps: int
    snapshot_ts_us: int     # chain/event time of the reserve snapshot


@dataclass(frozen=True)
class FillConfig:
    max_quote_age_us: int
    min_amount_in: int
    max_price_impact_bps: int
    on_impact_exceeded: str      # "reject" | "partial"
    adverse_slippage_bps: int    # conservative MEV / adverse-selection buffer
    network_fee_native: int      # charged for every *submitted* tx (filled/partial/failed)
    failure_rate_bps: int
    seed: int


@dataclass(frozen=True)
class Outcome:
    status: str                  # filled | partial | rejected | failed | no_route
    reject_reason: Optional[str]
    amount_in_used: int
    amount_out: int
    trading_fee_in: int
    adverse_buffer_out: int
    price_impact_bps: int
    network_fee_native: int
    quote_age_us: Optional[int]
    model_version: str = MODEL_VERSION


def cpmm_quote(reserve_in: int, reserve_out: int, fee_bps: int, amount_in: int):
    """Exact-in constant product quote. Returns (fee, in_net, out, impact_bps)."""
    fee = _ceil_div(_mul(amount_in, fee_bps), BPS)          # fee rounds UP
    in_net = amount_in - fee
    if in_net <= 0:
        return fee, 0, 0, 0
    denom = _add(reserve_in, in_net)
    out = _mul(in_net, reserve_out) // denom                 # out rounds DOWN
    impact_bps = _ceil_div(_mul(in_net, BPS), denom)         # impact rounds UP
    return fee, in_net, out, impact_bps


def max_amount_in_for_impact(reserve_in: int, fee_bps: int, cap_bps: int) -> int:
    """Largest (conservative) gross input whose price impact stays <= cap_bps."""
    if cap_bps >= BPS:
        return U128_MAX
    in_net_max = _mul(cap_bps, reserve_in) // (BPS - cap_bps)
    return _mul(in_net_max, BPS) // (BPS - fee_bps)


def _rejected(reason: str, age: Optional[int], impact: int = 0) -> Outcome:
    return Outcome("rejected", reason, 0, 0, 0, 0, impact, 0, age)


def simulate_fill(order: Order, snap: Optional[Snapshot], cfg: FillConfig) -> Outcome:
    # 1. route availability
    if snap is None:
        return Outcome("no_route", "no_snapshot", 0, 0, 0, 0, 0, 0, None)
    age = order.arrival_ts_us - snap.snapshot_ts_us
    # 2. look-ahead guard: a snapshot newer than arrival must never be used
    if age < 0:
        return _rejected("snapshot_from_future", age)
    # 3. quote freshness
    if age > cfg.max_quote_age_us:
        return _rejected("stale_quote", age)
    if snap.reserve_in == 0 or snap.reserve_out == 0 or snap.fee_bps >= BPS:
        return Outcome("no_route", "empty_pool", 0, 0, 0, 0, 0, 0, age)
    # 4. minimum executable amount (never silently round up - spec 15.2)
    if order.amount_in == 0 or order.amount_in < cfg.min_amount_in:
        return _rejected("below_minimum", age)
    try:
        amount = order.amount_in
        fee, in_net, out, impact = cpmm_quote(snap.reserve_in, snap.reserve_out, snap.fee_bps, amount)
        partial = False
        # 5. price impact cap
        if impact > cfg.max_price_impact_bps:
            if cfg.on_impact_exceeded != "partial":
                return _rejected("price_impact", age, impact)
            amount = min(amount, max_amount_in_for_impact(snap.reserve_in, snap.fee_bps, cfg.max_price_impact_bps))
            if amount == 0 or amount < cfg.min_amount_in:
                return _rejected("price_impact", age, impact)
            fee, in_net, out, impact = cpmm_quote(snap.reserve_in, snap.reserve_out, snap.fee_bps, amount)
            partial = True
        # 6. conservative adverse buffer (rounds against us)
        kept = _mul(out, BPS - cfg.adverse_slippage_bps) // BPS
        buffer = out - kept
    except Overflow:
        return _rejected("arithmetic_overflow", age)
    if kept == 0:
        return _rejected("dust_output", age, impact)
    # 7. transaction failure: submitted, fee burned, nothing swapped
    if failure_draw_bps(cfg.seed, order.order_seq) < cfg.failure_rate_bps:
        return Outcome("failed", "tx_failed", 0, 0, 0, 0, impact, cfg.network_fee_native, age)
    return Outcome("partial" if partial else "filled", None, amount, kept, fee, buffer, impact,
                   cfg.network_fee_native, age)


# ---------- wire format helpers (amounts are decimal strings on the wire, ADR-0005) ----------

_AMOUNT_FIELDS = {"amount_in", "reserve_in", "reserve_out", "min_amount_in", "network_fee_native",
                  "amount_in_used", "amount_out", "trading_fee_in", "adverse_buffer_out"}


def to_wire(obj) -> Optional[dict]:
    if obj is None:
        return None
    return {k: (str(v) if k in _AMOUNT_FIELDS else v) for k, v in asdict(obj).items()}


def from_wire(cls, d: Optional[dict]):
    if d is None:
        return None
    return cls(**{k: (int(v) if k in _AMOUNT_FIELDS else v) for k, v in d.items()})
