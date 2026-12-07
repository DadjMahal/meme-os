"""Data coverage score (spec 20: "do not run an exact replay without marking the gaps").

Deterministic, integer-only. Input: canonical MarketEvent v1 dicts. Output per pool:
  coverage_bps  - share of the observed span NOT lost to snapshot gaps longer than max_gap_us (0..10000)
  gaps          - [start_us, end_us] of every gap > max_gap_us between consecutive pool snapshots
  latency_us    - nearest-rank p50 / p95 of (observed_at_us - event_time_us): source -> collector delay
A pool with fewer than two snapshots has coverage None (unknown), never 0 or 10000.
"""
from typing import Iterable, List, Optional

SNAPSHOT_TYPES = ("pool_snapshot", "liquidity_change", "pool_created")
EXCLUDED_FINALITY = ("orphaned",)


def percentile_nearest_rank(sorted_values: List[int], pct: int) -> Optional[int]:
    if not sorted_values:
        return None
    rank = -(-pct * len(sorted_values) // 100)  # ceil without floats
    return sorted_values[max(1, rank) - 1]


def pool_coverage(events: Iterable[dict], max_gap_us: int) -> dict:
    if max_gap_us <= 0:
        raise ValueError("max_gap_us must be positive")
    pools = {}
    for e in events:
        if e.get("pool_id") is None or e["finality"] in EXCLUDED_FINALITY:
            continue
        p = pools.setdefault(e["pool_id"], {"snap": [], "lat": [], "n": 0})
        p["n"] += 1
        p["lat"].append(e["observed_at_us"] - e["event_time_us"])
        if e["event_type"] in SNAPSHOT_TYPES:
            p["snap"].append(e["observed_at_us"])
    out = {}
    for pool_id in sorted(pools):
        p = pools[pool_id]
        snaps, lat = sorted(p["snap"]), sorted(p["lat"])
        gaps, lost, coverage = [], 0, None
        if len(snaps) >= 2:
            for a, b in zip(snaps, snaps[1:]):
                if b - a > max_gap_us:
                    gaps.append([a, b])
                    lost += b - a - max_gap_us
            span = snaps[-1] - snaps[0]
            coverage = 10000 if span == 0 else (span - lost) * 10000 // span
        out[pool_id] = {
            "events": p["n"], "snapshots": len(snaps), "coverage_bps": coverage, "gaps": gaps,
            "max_gap_us": max((b - a for a, b in zip(snaps, snaps[1:])), default=None),
            "latency_us": {"p50": percentile_nearest_rank(lat, 50), "p95": percentile_nearest_rank(lat, 95)},
            "replay_grade": None if coverage is None else ("exact" if not gaps else "gapped"),
        }
    return out
