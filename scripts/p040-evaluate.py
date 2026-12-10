#!/usr/bin/env python3
"""P-040 — evaluate baseline-v0 against the hidden labels.

The labels live OUTSIDE the repository on purpose (ADR-0015): this script is their only reader, and nothing it
prints goes back into the pipeline. Evaluation is allowed to report bad numbers; the parameters in
`docs/analytics/BASELINE-V0.md` are not tuned against this file.

    LABELS=/path/outside/repo/labels.json python3 scripts/p040-evaluate.py

Label file shape:
    {"tokens": {"token:x": "rug_pull" | "wash_ring" | "organic" | "pump_dump"},
     "snipers": ["wallet:a", ...],
     "smart_wallets": ["wallet:b", ...]}
"""
import json
import os
import subprocess
import sys

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(REPO, "services", "research"))

from memeos_research import baseline  # noqa: E402


def psql(query: str) -> list:
    out = subprocess.run(
        ["docker", "compose", "exec", "-T", "postgres", "psql", "-U", "memeos", "-d", "memeos", "-tAF", "\x1f", "-c", query],
        cwd=REPO, capture_output=True, text=True, check=True,
    ).stdout
    return [line.split("\x1f") for line in out.splitlines() if line.strip()]


def load_events() -> list:
    rows = psql(
        """
        select coalesce(asset_ref,''), coalesce(pool_ref,''), coalesce(wallet_ref,''), coalesce(side,''),
               coalesce(quantity::text,''), coalesce(quote_amount::text,''), coalesce(reserve_quote::text,''),
               event_type, source_id,
               (extract(epoch from event_time)*1000000)::bigint,
               (extract(epoch from observed_at)*1000000)::bigint
          from market_events order by observed_at, event_id
        """
    )
    events = []
    for r in rows:
        events.append({
            "asset_ref": r[0] or None, "pool_ref": r[1] or None, "wallet_ref": r[2] or None,
            "side": r[3] or None,
            "quantity": int(r[4]) if r[4] else None,
            "quote_amount": int(r[5]) if r[5] else None,
            "reserve_quote": int(r[6]) if r[6] else None,
            "event_type": r[7], "source_id": r[8],
            "event_time_us": int(r[9]), "observed_at_us": int(r[10]),
        })
    return events


def rate(tp: int, fp: int, fn: int) -> dict:
    precision = tp / (tp + fp) if tp + fp else None
    recall = tp / (tp + fn) if tp + fn else None
    f1 = None
    if precision is not None and recall is not None and precision + recall > 0:
        f1 = 2 * precision * recall / (precision + recall)

    return {"tp": tp, "fp": fp, "fn": fn, "precision": precision, "recall": recall, "f1": f1}


def fmt(value) -> str:
    return "n/a" if value is None else f"{value:.3f}"


def main() -> int:
    labels_path = os.environ.get("LABELS")
    if not labels_path or not os.path.isfile(labels_path):
        print("LABELS=<path to labels.json outside the repo> is required (ADR-0015: labels never enter git)")
        return 2

    labels = json.load(open(labels_path, encoding="utf-8"))
    events = load_events()
    if not events:
        print("market_events is empty: load a scenario first")
        return 2

    scores = baseline.token_scores(events)
    clusters = baseline.wallet_clusters(events)
    wallets = baseline.wallet_metrics(events)
    alerts = baseline.liquidity_drop_alerts(events)

    flagged_pools = {a["subject_id"] for a in alerts}
    pool_of = {}
    for e in events:
        if e.get("asset_ref") and e.get("pool_ref"):
            pool_of.setdefault(e["asset_ref"], e["pool_ref"])

    # --- rug tokens: "flagged" = a liquidity crash alert for the token's pool -----------------------------
    tp = fp = fn = 0
    for token, label in labels.get("tokens", {}).items():
        flagged = pool_of.get(token) in flagged_pools
        if label == "rug_pull":
            if flagged:
                tp += 1
            else:
                fn += 1
        elif flagged:
            fp += 1

    rug = rate(tp, fp, fn)

    # --- rings: "flagged" = a cluster whose members traded that token --------------------------------------
    cluster_wallets = {w for c in clusters for w in c["wallets"]}
    ring_tp = ring_fp = ring_fn = 0
    for token, label in labels.get("tokens", {}).items():
        traders = {e["wallet_ref"] for e in events if e.get("asset_ref") == token and e.get("wallet_ref")}
        flagged = len(traders & cluster_wallets) >= 2
        if label == "wash_ring":
            if flagged:
                ring_tp += 1
            else:
                ring_fn += 1
        elif flagged:
            ring_fp += 1

    ring = rate(ring_tp, ring_fp, ring_fn)

    # --- snipers: a sniper is a wallet whose median hold is under 5 minutes and that trades the labelled token
    snipers = set(labels.get("snipers", []))
    detected_snipers = {
        w for w, m in wallets.items()
        if m["median_hold_s"] is not None and m["median_hold_s"] < 300 and m["trades"] >= 5
    }
    sniper = rate(len(snipers & detected_snipers), len(detected_snipers - snipers), len(snipers - detected_snipers))

    # --- smart wallets: where do the labelled ones land in the P&L ranking? --------------------------------
    ranked = sorted(wallets.items(), key=lambda kv: -kv[1]["realized_pnl_quote"])
    position = {w: i + 1 for i, (w, _) in enumerate(ranked)}
    smart = [w for w in labels.get("smart_wallets", []) if w in position]
    smart_positions = sorted(position[w] for w in smart)
    median_position = smart_positions[len(smart_positions) // 2] if smart_positions else None
    top_quartile = (
        sum(1 for p in smart_positions if p <= max(1, len(ranked) // 4)) / len(smart_positions)
        if smart_positions else None
    )

    print("P-040 — baseline-v0 vs hidden labels")
    print(f"events={len(events)} tokens={len(scores)} clusters={len(clusters)} wallets={len(wallets)}")
    print()
    for name, result in (("rug tokens", rug), ("wash rings", ring), ("snipers", sniper)):
        print(f"{name:12s} precision={fmt(result['precision'])} recall={fmt(result['recall'])} "
              f"f1={fmt(result['f1'])} (tp={result['tp']} fp={result['fp']} fn={result['fn']})")
    print()
    print(f"smart wallets in ranking: {len(smart)}/{len(labels.get('smart_wallets', []))} placed, "
          f"median position={median_position} of {len(ranked)}, "
          f"in top quartile={fmt(top_quartile)}")

    summary = {
        "rug_tokens": rug, "wash_rings": ring, "snipers": sniper,
        "smart_wallets": {
            "labelled": len(labels.get("smart_wallets", [])),
            "placed": len(smart),
            "median_position": median_position,
            "ranking_size": len(ranked),
            "top_quartile_share": top_quartile,
        },
    }
    out = os.environ.get("OUT", os.path.join(REPO, "reports", "sprint-03", "P-040.json"))
    os.makedirs(os.path.dirname(out), exist_ok=True)
    json.dump(summary, open(out, "w", encoding="utf-8"), indent=2)
    print(f"\nwrote {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
