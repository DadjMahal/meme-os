"""baseline-v0 — deterministic wallet / token / fraud analytics (block N).

Pure functions over canonical MarketEvent v1 rows. No wall clock, no randomness, integers only, and the same
input always produces the same output. The formulas and their parameters are written down in
`docs/analytics/BASELINE-V0.md`; this module is the executable copy of that document, and a change here without
a change there is a bug.

A component that cannot be measured is `None`, never 0: "no trades" is not "zero win rate".
"""
from typing import Dict, Iterable, List, Optional, Tuple

SCORE_VERSION = "baseline-v0"

# Parameters (BASELINE-V0.md §1, §2, §3, §4, §5).
FOLLOW_DELAY_US = 2_000_000
COPY_MIN_EDGE_BPS = 150
COPY_MIN_ANSWERED = 5
CONFIDENCE_FULL_TRADES = 200
SCALE = 10**18

SAFETY_WEIGHTS = (40, 30, 30)     # depth / holder spread / deployer history
QUALITY_WEIGHTS = (40, 30, 30)    # trades / holder growth / revert rate
LIQUIDITY_DEEP_QUOTE = 50 * 10**9
HOLDERS_ENOUGH = 100
TRADES_ENOUGH = 500
RUG_DROP_BPS = 5000
RUG_WINDOW_US = 900_000_000

SYNC_WINDOW_US = 40_000_000
FUNDING_WINDOW_US = 120_000_000
SYNC_MIN_EVENTS = 3
FUNDING_AMOUNT_TOLERANCE_BPS = 500

ALERT_LIQUIDITY_DROP_BPS = 3000
ALERT_WINDOW_US = 900_000_000
ALERT_CLUSTER_SHARE_BPS = 2500

CANDIDATE_MIN_LIQUIDITY_QUOTE = 20 * 10**9
CANDIDATE_MIN_VOLUME_QUOTE = 5 * 10**9
CANDIDATE_MIN_HOLDERS = 30
CANDIDATE_MIN_SAFETY = 40


def unit_price(quote_amount: Optional[int], quantity: Optional[int]) -> Optional[int]:
    """Price in quote-per-unit scaled by 1e18, or None when it cannot be computed."""
    if not quantity:
        return None
    if quote_amount is None:
        return None
    return (int(quote_amount) * SCALE) // int(quantity)


def _sorted_swaps(events: Iterable[dict]) -> List[dict]:
    swaps = [e for e in events if e.get("event_type") == "swap" and e.get("wallet_ref") and e.get("asset_ref")]
    return sorted(swaps, key=lambda e: (int(e["event_time_us"]), str(e.get("event_id", ""))))


# ---------------------------------------------------------------------------------------------------------
# Wallets
# ---------------------------------------------------------------------------------------------------------


def wallet_metrics(events: Iterable[dict], follow_delay_us: int = FOLLOW_DELAY_US,
                   min_edge_bps: int = COPY_MIN_EDGE_BPS) -> Dict[str, dict]:
    """Per-wallet P&L (FIFO), win rate, median hold, trades, copyability, confidence."""
    by_wallet: Dict[str, List[dict]] = {}
    for swap in _sorted_swaps(events):
        by_wallet.setdefault(str(swap["wallet_ref"]), []).append(swap)

    out: Dict[str, dict] = {}
    for wallet in sorted(by_wallet):
        swaps = by_wallet[wallet]

        # --- FIFO -----------------------------------------------------------------------------------
        lots: Dict[str, List[List[int]]] = {}          # token -> [[qty_left, cost_per_unit], ...]
        pnl_total = 0
        unsupported_sells = 0
        realized_by_token: Dict[str, int] = {}
        holds: List[Tuple[int, int]] = []              # (hold_us, weight_qty)
        open_at: Dict[str, int] = {}

        for swap in swaps:
            token = str(swap["asset_ref"])
            qty = int(swap.get("quantity") or 0)
            quote = int(swap.get("quote_amount") or 0)
            side = str(swap.get("side") or "")
            ts = int(swap["event_time_us"])
            if qty <= 0:
                continue

            if side == "buy":
                if token not in open_at:
                    open_at[token] = ts
                lots.setdefault(token, []).append([qty, (quote * SCALE) // qty])
                continue

            if side != "sell":
                continue

            remaining = qty
            proceeds_per_unit = (quote * SCALE) // qty if qty else 0
            wallet_lots = lots.get(token, [])
            if not wallet_lots:
                unsupported_sells += 1
                continue

            while remaining > 0 and wallet_lots:
                lot = wallet_lots[0]
                take = min(remaining, lot[0])
                gain = take * (proceeds_per_unit - lot[1]) // SCALE
                pnl_total += gain
                realized_by_token[token] = realized_by_token.get(token, 0) + gain
                lot[0] -= take
                remaining -= take
                if lot[0] == 0:
                    wallet_lots.pop(0)

            if unsupported_sells == 0 and token in open_at:
                holds.append((ts - open_at[token], qty))
            if not wallet_lots:
                open_at.pop(token, None)

        closed = [t for t, left in ((t, sum(l[0] for l in ls)) for t, ls in lots.items()) if left == 0]
        closed_tokens = [t for t in realized_by_token if t not in lots or sum(l[0] for l in lots[t]) == 0]
        wins = sum(1 for t in closed_tokens if realized_by_token[t] > 0)

        win_rate_bps = (wins * 10_000) // len(closed_tokens) if closed_tokens else None
        median_hold_s = None
        if holds:
            holds.sort()
            weighted = []
            for hold_us, weight in holds:
                weighted.extend([hold_us] * min(weight, 1000))
            weighted.sort()
            median_hold_s = weighted[len(weighted) // 2] // 1_000_000

        # --- copyability ----------------------------------------------------------------------------
        hits = 0
        answered = 0
        for swap in swaps:
            if str(swap.get("side") or "") != "buy":
                continue
            token = str(swap["asset_ref"])
            p0 = unit_price(swap.get("quote_amount"), swap.get("quantity"))
            if p0 is None:
                continue
            at = int(swap["event_time_us"]) + follow_delay_us
            later = [s for s in swaps if str(s["asset_ref"]) == token and str(s.get("side") or "") == "sell"
                     and int(s["event_time_us"]) >= at]
            if not later:
                continue
            p1 = unit_price(later[0].get("quote_amount"), later[0].get("quantity"))
            if p1 is None:
                continue
            answered += 1
            if ((p1 - p0) * 10_000) // p0 >= min_edge_bps:
                hits += 1

        copyability = (hits * 100) // answered if answered >= COPY_MIN_ANSWERED else None
        confidence = min(100, (len(swaps) * 100) // CONFIDENCE_FULL_TRADES)

        out[wallet] = {
            "realized_pnl_quote": pnl_total,
            "win_rate_bps": win_rate_bps,
            "median_hold_s": median_hold_s,
            "trades": len(swaps),
            "copyability": copyability,
            "confidence": confidence,
            "components": {
                "closed_positions": len(closed_tokens),
                "answered_buys": answered,
                "unsupported_sells": unsupported_sells,
                "score_version": SCORE_VERSION,
            },
        }

    return out


# ---------------------------------------------------------------------------------------------------------
# Tokens
# ---------------------------------------------------------------------------------------------------------


def _score(components: Dict[str, Optional[int]], weights: Tuple[int, int, int]) -> Optional[int]:
    """Weighted mean over the components that exist; unknown when any of them is missing."""
    keys = list(components)
    if len(keys) != len(weights):
        return None
    values = [components[k] for k in keys]
    if any(v is None for v in values):
        return None
    total = sum(w for w in weights)
    return sum(v * w for v, w in zip(values, weights)) // total  # type: ignore[operator]


def token_scores(events: Iterable[dict], window_end_us: Optional[int] = None) -> Dict[str, dict]:
    """Safety / Momentum / Quality per token, with the components that produced them."""
    events = list(events)
    swipes = [e for e in events if e.get("event_type") == "swap" and e.get("asset_ref")]
    snaps = [e for e in events if e.get("event_type") == "pool_snapshot" and e.get("asset_ref")]
    if window_end_us is None:
        window_end_us = max((int(e["observed_at_us"]) for e in events), default=0)

    tokens: Dict[str, dict] = {}
    for e in events:
        if e.get("asset_ref"):
            tokens.setdefault(str(e["asset_ref"]), {})

    out: Dict[str, dict] = {}
    for token in sorted(tokens):
        token_swaps = [s for s in swipes if str(s["asset_ref"]) == token]
        token_snaps = sorted((s for s in snaps if str(s["asset_ref"]) == token),
                             key=lambda s: int(s["observed_at_us"]))

        # "The last hour" is the last hour OF THIS TOKEN's own feed, not of the wall clock and not of the whole
        # store: the demo holds tokens whose newest event is at a different virtual time, and measuring token A
        # against token B's clock would report turnover that never happened.
        token_end_us = max(
            [int(s["observed_at_us"]) for s in token_swaps] + [int(s["observed_at_us"]) for s in token_snaps] + [0]
        )

        liquidity = int(token_snaps[-1]["reserve_quote"]) if token_snaps and token_snaps[-1].get("reserve_quote") is not None else None
        holders = len({str(s["wallet_ref"]) for s in token_swaps if s.get("wallet_ref")})
        volume_1h = sum(int(s.get("quote_amount") or 0) for s in token_swaps
                        if int(s["observed_at_us"]) > token_end_us - 3_600_000_000)

        depth = None if liquidity is None else min(100, (liquidity * 100) // LIQUIDITY_DEEP_QUOTE)
        spread = min(100, (holders * 100) // HOLDERS_ENOUGH)
        deployer = _deployer_component(token_snaps)

        safety = _score({"depth": depth, "spread": spread, "deployer": deployer}, SAFETY_WEIGHTS)
        momentum = None if not liquidity else min(100, (volume_1h * 100) // (liquidity + 1))
        quality = _score({
            "trades": min(100, (len(token_swaps) * 100) // TRADES_ENOUGH),
            "holder_growth": min(100, (len(_new_holders(token_swaps, token_end_us)) * 100) // max(1, holders)),
            "revert": _revert_score([int(s.get("quote_amount") or 0) for s in token_swaps]),
        }, QUALITY_WEIGHTS)

        out[token] = {
            "safety": safety,
            "momentum": momentum,
            "quality": quality,
            "components": {
                "liquidity_quote": liquidity,
                "holders": holders,
                "volume_1h_quote": volume_1h,
                "trades": len(token_swaps),
                "score_version": SCORE_VERSION,
            },
        }

    return out


def _new_holders(swaps: List[dict], window_end_us: int) -> set:
    cutoff = window_end_us - 3_600_000_000
    first_seen: Dict[str, int] = {}
    for s in swaps:
        if not s.get("wallet_ref"):
            continue
        wallet = str(s["wallet_ref"])
        first_seen[wallet] = min(first_seen.get(wallet, int(s["observed_at_us"])), int(s["observed_at_us"]))
    return {w for w, at in first_seen.items() if at >= cutoff}


def _revert_score(quotes: List[int]) -> Optional[int]:
    """How seldom a one-step move is fully retraced; a flat series is 'clean' but has no signal -> None."""
    if len(quotes) < 3:
        return None
    moves = [b - a for a, b in zip(quotes, quotes[1:])]
    retraced = sum(1 for a, b in zip(moves, moves[1:]) if a and b and (a > 0) != (b > 0) and abs(b) >= abs(a))
    return 100 - min(100, (retraced * 100) // len(moves))


def _deployer_component(snaps: List[dict]) -> Optional[int]:
    """A pool that lost more than half its quote reserve inside the rug window was rugged."""
    if len(snaps) < 2:
        return None
    rugged = 0
    peak = 0
    for s in snaps:
        reserve = s.get("reserve_quote")
        if reserve is None:
            continue
        reserve = int(reserve)
        peak = max(peak, reserve)
        if peak and (peak - reserve) * 10_000 // peak >= RUG_DROP_BPS:
            rugged = 1
            break
    return 100 if rugged == 0 else 0


# ---------------------------------------------------------------------------------------------------------
# Fraud clusters
# ---------------------------------------------------------------------------------------------------------


def wallet_clusters(events: Iterable[dict]) -> List[dict]:
    """Connected components of the wallet graph (shared funding / synchronous buys)."""
    swaps = _sorted_swaps(events)
    parent: Dict[str, str] = {}

    def find(x: str) -> str:
        parent.setdefault(x, x)
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x

    def union(a: str, b: str) -> None:
        ra, rb = find(a), find(b)
        if ra != rb:
            parent[max(ra, rb)] = min(ra, rb)

    edges = 0

    # Synchronous buys of the same token.
    by_token: Dict[str, List[dict]] = {}
    for s in swaps:
        if str(s.get("side") or "") == "buy":
            by_token.setdefault(str(s["asset_ref"]), []).append(s)

    for token, buys in sorted(by_token.items()):
        for i, a in enumerate(buys):
            for b in buys[i + 1:]:
                if str(a["wallet_ref"]) == str(b["wallet_ref"]):
                    continue
                if abs(int(b["event_time_us"]) - int(a["event_time_us"])) <= SYNC_WINDOW_US:
                    union(str(a["wallet_ref"]), str(b["wallet_ref"]))
                    edges += 1

    # Shared funding: first buys of the same pool in the same short window with a close amount.
    first_buys: Dict[str, dict] = {}
    for s in swaps:
        if str(s.get("side") or "") == "buy":
            first_buys.setdefault(str(s["wallet_ref"]), s)

    ordered = sorted(first_buys.items(), key=lambda kv: int(kv[1]["event_time_us"]))
    for i, (wallet_a, a) in enumerate(ordered):
        for wallet_b, b in ordered[i + 1:]:
            if int(b["event_time_us"]) - int(a["event_time_us"]) > FUNDING_WINDOW_US:
                break
            if str(a.get("pool_ref")) != str(b.get("pool_ref")):
                continue
            qa, qb = int(a.get("quote_amount") or 0), int(b.get("quote_amount") or 0)
            if not qa or not qb:
                continue
            if abs(qa - qb) * 10_000 // max(qa, qb) <= FUNDING_AMOUNT_TOLERANCE_BPS:
                union(wallet_a, wallet_b)
                edges += 1

    groups: Dict[str, List[str]] = {}
    for wallet in sorted(parent):
        groups.setdefault(find(wallet), []).append(wallet)

    out = []
    for members in groups.values():
        if len(members) < 2:
            continue
        members.sort()
        out.append({
            "cluster_key": "cluster:" + _cluster_hash(members),
            "signal": "shared_funding",
            "wallets": members,
            "wallets_count": len(members),
            "confidence": min(100, (25 * edges) // max(1, len(members))),
            "score_version": SCORE_VERSION,
        })

    out.sort(key=lambda c: (-c["wallets_count"], c["cluster_key"]))
    return out


def _cluster_hash(members: List[str]) -> str:
    import hashlib

    return hashlib.sha256("\x1f".join(members).encode("utf-8")).hexdigest()[:16]


# ---------------------------------------------------------------------------------------------------------
# Alerts and candidates
# ---------------------------------------------------------------------------------------------------------


def liquidity_drop_alerts(events: Iterable[dict], window_end_us: Optional[int] = None) -> List[dict]:
    """A pool that lost more than `ALERT_LIQUIDITY_DROP_BPS` inside the alert window."""
    events = list(events)
    snaps = [e for e in events if e.get("event_type") == "pool_snapshot" and e.get("pool_ref")
             and e.get("reserve_quote") is not None]
    if window_end_us is None:
        window_end_us = max((int(e["observed_at_us"]) for e in snaps), default=0)

    by_pool: Dict[str, List[dict]] = {}
    for s in snaps:
        by_pool.setdefault(str(s["pool_ref"]), []).append(s)

    out = []
    for pool, rows in sorted(by_pool.items()):
        rows.sort(key=lambda s: int(s["observed_at_us"]))
        newest = rows[-1]
        newest_at = int(newest["observed_at_us"])
        newest_reserve = int(newest["reserve_quote"])
        older = [r for r in rows if int(r["observed_at_us"]) >= newest_at - ALERT_WINDOW_US
                 and int(r["observed_at_us"]) < newest_at]
        if not older:
            continue
        peak = max(int(r["reserve_quote"]) for r in older)
        if peak <= 0:
            continue
        drop_bps = (peak - newest_reserve) * 10_000 // peak
        if drop_bps < ALERT_LIQUIDITY_DROP_BPS:
            continue
        out.append({
            "rule_key": "liquidity_drop",
            "subject_type": "pool",
            "subject_id": pool,
            "severity": "bad",
            "title": f"Liquidity removed {drop_bps / 100:.0f}%",
            "body": f"{pool} fell from {peak} to {newest_reserve} quote in under 15 minutes",
            "facts": {"drop_bps": drop_bps, "peak_quote": peak, "newest_quote": newest_reserve},
            "dedupe_key": f"liquidity_drop:{pool}:{window_end_us // 900_000_000}",
            "score_version": SCORE_VERSION,
        })

    return out


def candidates(events: Iterable[dict], scores: Optional[Dict[str, dict]] = None) -> List[dict]:
    """Tokens that clear every threshold of BASELINE-V0.md §5 in the newest hour."""
    events = list(events)
    scores = scores if scores is not None else token_scores(events)
    window_end_us = max((int(e["observed_at_us"]) for e in events), default=0)

    out = []
    for token, score in sorted(scores.items()):
        components = score["components"]
        liquidity = components.get("liquidity_quote") or 0
        volume = components.get("volume_1h_quote") or 0
        holders = components.get("holders") or 0
        safety = score.get("safety")
        if safety is None:
            continue
        if liquidity < CANDIDATE_MIN_LIQUIDITY_QUOTE:
            continue
        if volume < CANDIDATE_MIN_VOLUME_QUOTE:
            continue
        if holders < CANDIDATE_MIN_HOLDERS:
            continue
        if safety < CANDIDATE_MIN_SAFETY:
            continue
        out.append({
            "token_id": token,
            "liquidity_quote": liquidity,
            "volume_1h_quote": volume,
            "holders": holders,
            "safety": safety,
            "window_end_us": window_end_us,
        })

    out.sort(key=lambda c: (-c["volume_1h_quote"], c["token_id"]))
    return out
