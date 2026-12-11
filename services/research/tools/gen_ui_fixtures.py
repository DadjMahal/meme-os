"""Deterministic dummy data for every UI resource (frontend-first, ADR-0009).

    python tools/gen_ui_fixtures.py        # rewrites contracts/ui/v1/fixtures/*.json

Rules:
  * Everything here is FAKE and must look fake: ids are "token:demo-N" / "wallet:demo-N".
  * Seeded per resource -> byte-identical output on every run (CI checks `git diff --exit-code`).
  * Shapes follow contracts/ui/v1/WIDGETS.md. Unknown values are None on purpose, so the UI's
    "unknown" rendering is exercised from day one (spec 14.2).
  * When a resource goes live its fixture STAYS: it is the contract example for the shape-parity test.
"""
import json
import pathlib
import random

ROOT = pathlib.Path(__file__).resolve().parents[3] / "contracts"
OUT = ROOT / "ui/v1/fixtures"
BUILDERS = {}


def fixture(key):
    def deco(fn):
        BUILDERS[key] = fn
        return fn
    return deco


def dec(rng, lo, hi, places=2):
    """Decimal STRING (never a float on the wire outside chart coordinates)."""
    return f"{rng.uniform(lo, hi):.{places}f}"


def tiles(*items):
    return {"tiles": [{"label": l, "value": v, "unit": u, "state": s, "hint": h} for (l, v, u, s, h) in items]}


def table(columns, rows):
    cols = [{"key": k, "label": l, "align": a} for (k, l, a) in columns]
    return {"columns": cols, "rows": [dict(zip([c["key"] for c in cols], r)) for r in rows]}


def line(x_label, y_label, **series):
    return {"x_label": x_label, "y_label": y_label, "series": [{"name": n, "points": p} for n, p in series.items()]}


def bars(x_label, y_label, items):
    return {"x_label": x_label, "y_label": y_label, "bars": [{"label": l, "value": v, "note": n} for (l, v, n) in items]}


def items(*rows):
    return {"items": [{"title": t, "body": b, "tag": g, "severity": s, "at": a} for (t, b, g, s, a) in rows]}


def kv(*pairs):
    return {"pairs": [{"k": k, "v": v} for k, v in pairs]}


def walk(rng, n, start, step, floor=None):
    y, out = start, []
    for x in range(n):
        y += rng.uniform(-step, step * 1.15)
        if floor is not None:
            y = max(floor, y)
        out.append([x, round(y, 2)])
    return out


L, Rr = "left", "right"
T = "2026-12-07T00:%02d:00Z"


@fixture("system.pulse")
def _(r):
    return tiles(("Events / sec", "412", None, "ok", "ingest"), ("Ingest lag p95", "180", "ms", "ok", None),
                 ("Queue depth", "37", None, "ok", "NATS + Horizon"), ("Running simulations", "2", None, "ok", "paper"),
                 ("AI cost today", "0.84", "USD", "ok", None), ("Risk blocks 24h", "5", None, "warn", None),
                 ("Clock drift", None, "ms", "unknown", "not measured yet"))


@fixture("system.services")
def _(r):
    rows = [(n, s, lag, hb) for n, s, lag, hb in [
        ("web (Laravel)", "ok", "-", T % 1), ("postgres", "ok", "-", T % 1), ("redis", "ok", "-", T % 1), ("nats", "ok", "-", T % 1),
        ("ingestor (Rust)", "degraded", "2400 ms", T % 0), ("sim-runner (Rust)", "ok", "-", T % 1),
        ("research-worker (Python)", "ok", "-", T % 1), ("scheduler", "ok", "-", T % 1), ("ai gateway", None, None, None)]]
    return table([("service", "Service", L), ("status", "Status", L), ("lag", "Lag", Rr), ("heartbeat", "Last heartbeat", L)], rows)


@fixture("market.pulse")
def _(r):
    return line("hour", "count", new_tokens=walk(r, 24, 140, 30, 20), new_pools=walk(r, 24, 60, 14, 5))


def token_rows(r, n):
    rows = []
    for i in range(1, n + 1):
        unknown = i % 7 == 0
        rows.append((f"token:demo-{i}", f"DEMO{i}", f"{r.randint(1, 600)} min", dec(r, 5, 900, 1), dec(r, 1, 400, 1),
                     str(r.randint(20, 4000)), None if unknown else str(r.randint(5, 98)), r.choice(["new", "watch", "watch", "risky"])))
    return rows


TOKEN_COLS = [("token_id", "Token", L), ("symbol", "Symbol", L), ("age", "Age", Rr), ("liquidity_sol", "Liquidity, SOL", Rr),
              ("volume_1h_sol", "Volume 1h, SOL", Rr), ("holders", "Holders", Rr), ("safety", "Safety 0-100", Rr), ("state", "State", L)]


@fixture("candidates.new")
def _(r):
    return table(TOKEN_COLS, token_rows(r, 8))


@fixture("market.tokens")
def _(r):
    return table(TOKEN_COLS, token_rows(r, 20))


@fixture("risk.alerts")
def _(r):
    return items(("Deployer linked to 3 rugged tokens", "token:demo-4 — shared funding source with 3 dead pools", "token", "bad", T % 2),
                 ("Liquidity removed 62%", "pool:demo-11 within 4 minutes", "pool", "bad", T % 5),
                 ("Ingest lag above threshold", "ingestor p95 2.4 s", "system", "warn", T % 7),
                 ("Wallet cluster buying in sync", "7 wallets, 40 s window, token:demo-9", "fraud", "warn", T % 9),
                 ("Coverage gap", "pool:demo-2 has no snapshots for 14 min — replay marked incomplete", "data", "info", T % 12))


@fixture("performance.summary")
def _(r):
    return tiles(("Paper net P&L 7d", "-0.42", "SOL", "warn", "after all costs"), ("Fill rate", "71.3", "%", "ok", None),
                 ("Avg added latency", "850", "ms", "ok", "signal -> simulated fill"), ("Max drawdown", "18.4", "%", "warn", None),
                 ("Break-even budget", None, "SOL", "unknown", "needs Budget Lab (Phase 4)"))


@fixture("market.new_pools")
def _(r):
    rows = [(f"pool:demo-{i}", f"DEMO{i}/SOL", r.choice(["cpmm", "cpmm", "bonding_curve"]), dec(r, 2, 300, 1), str(r.choice([25, 30, 100])), T % (i % 60))
            for i in range(1, 11)]
    return table([("pool_id", "Pool", L), ("pair", "Pair", L), ("model", "Model", L), ("liquidity_sol", "Liquidity, SOL", Rr),
                  ("fee_bps", "Fee, bps", Rr), ("created_at", "Created", L)], rows)


@fixture("market.liquidity_changes")
def _(r):
    return bars("pool", "change, %", [(f"DEMO{i}", round(r.uniform(-70, 60), 1), None) for i in range(1, 9)] + [("DEMO9", None, "no snapshot")])


@fixture("wallets.ranking")
def _(r):
    rows = []
    for i in range(1, 16):
        rows.append((f"wallet:demo-{i}", r.choice(["sniper", "swing", "scalper", "insider?"]), dec(r, -20, 140, 2), dec(r, 30, 80, 1),
                     str(r.randint(12, 900)), None if i % 5 == 0 else str(r.randint(10, 95)), dec(r, 0.3, 0.95, 2)))
    return table([("wallet_id", "Wallet", L), ("style", "Style", L), ("pnl_30d_sol", "Realized P&L 30d, SOL", Rr), ("win_rate", "Win rate, %", Rr),
                  ("trades", "Trades", Rr), ("copyability", "Copyability 0-100", Rr), ("confidence", "Confidence", Rr)], rows)


@fixture("wallets.profile")
def _(r):
    return kv(("Wallet", "wallet:demo-1"), ("Style", "sniper"), ("First seen", "2026-09-14"), ("Trades", "412"),
              ("Median hold", "6 min"), ("Latency sensitivity", "high — edge gone after +2 s"), ("Funding source", None),
              ("Score version", "wallet-score-v0 (dummy)"))


@fixture("wallets.equity_curve")
def _(r):
    return line("day", "SOL", realized=walk(r, 30, 10, 2.2), unrealized=walk(r, 30, 2, 1.5, 0), drawdown=[[x, -abs(y) / 3] for x, y in walk(r, 30, 3, 1.5)])


@fixture("wallets.hold_time_hist")
def _(r):
    return bars("hold time", "trades", [(b, r.randint(5, 140), None) for b in ["<1m", "1-5m", "5-15m", "15-60m", "1-4h", "4-24h", ">1d"]])


@fixture("tokens.dossier")
def _(r):
    return kv(("Token", "token:demo-1 (DEMO1)"), ("Chain", "solana"), ("Deployer", "wallet:demo-77"), ("Deployer history", "4 tokens, 3 dead"),
              ("Mint authority", "revoked"), ("Freeze authority", None), ("Top-10 holders", "41.2 %"), ("LP locked", None),
              ("Evidence", "12 on-chain facts, 2 provider estimates"))


@fixture("tokens.subscores")
def _(r):
    return bars("subscore", "0-100", [("Safety", 34, "deployer history"), ("Momentum", 78, None), ("Quality", None, "not computed yet")])


@fixture("tokens.timeline")
def _(r):
    return line("minute", "indexed to 100", price=walk(r, 60, 100, 9, 5), liquidity=walk(r, 60, 100, 4, 10), holders=walk(r, 60, 100, 3, 50))


@fixture("fraud.clusters")
def _(r):
    rows = [(f"cluster:demo-{i}", str(r.randint(3, 40)), r.choice(["shared funding", "synchronous buys", "wash loop"]), dec(r, 0.3, 0.95, 2),
             f"token:demo-{r.randint(1, 20)}") for i in range(1, 8)]
    return table([("cluster_id", "Cluster", L), ("wallets", "Wallets", Rr), ("signal", "Signal", L), ("confidence", "Confidence", Rr), ("example", "Example token", L)], rows)


@fixture("fraud.cases")
def _(r):
    return items(("cluster:demo-2 — likely one operator", "Alternative hypothesis: shared CEX withdrawal wallet. Weak signal, not an accusation.", "AI", "warn", T % 3),
                 ("cluster:demo-5 — wash loop", "Volume circulates between 4 wallets; net flow near zero.", "AI", "bad", T % 8),
                 ("cluster:demo-6 — insufficient evidence", None, "AI", "info", T % 20))


@fixture("simulations.runs")
def _(r):
    rows = []
    for i in range(1, 9):
        st = r.choice(["completed", "completed", "completed", "running", "failed"])
        done = st == "completed"
        rows.append((f"run:demo-{i}", r.choice(["historical_replay", "live_paper", "mirror_copy"]), "paper", st, f"mirror-v{r.randint(1, 3)}",
                     dec(r, -1.5, 2.5, 4) if done else None, dec(r, 40, 95, 1) if done else None, ("%016x" % r.getrandbits(64)) if done else None))
    return table([("run_id", "Run", L), ("mode", "Mode", L), ("environment", "Env", L), ("status", "Status", L), ("strategy", "Strategy", L),
                  ("net_pnl_sol", "Net P&L, SOL", Rr), ("fill_rate", "Fill rate, %", Rr), ("result_hash", "Result hash", L)], rows)


@fixture("simulations.latency_curve")
def _(r):
    xs = [0, 100, 250, 500, 1000, 2000, 4000, 8000]
    return line("added delay, ms", "value", net_pnl_sol=[[x, round(2.4 - x / 1400 + r.uniform(-0.1, 0.1), 2)] for x in xs],
                fill_rate_pct=[[x, round(max(5, 92 - x / 110), 1)] for x in xs])


@fixture("simulations.comparison")
def _(r):
    rows = [("Net P&L, SOL", "1.2400", "0.3100", "2.9000"), ("Fill rate, %", "71.3", "100.0", None), ("Max drawdown, %", "18.4", "9.1", "22.0"),
            ("Trades", "84", "84", "91"), ("Total costs, SOL", "0.4100", "0.0000", None)]
    return table([("metric", "Metric", L), ("strategy", "Strategy (paper)", Rr), ("baseline", "Baseline, no costs", Rr), ("source", "Source wallet (actual)", Rr)], rows)


BUDGETS = ["1", "5", "10", "25", "50", "100", "250", "500", "1000"]


@fixture("budget.ladder")
def _(r):
    rows = []
    for b in BUDGETS:
        ok = int(b) >= 10
        rows.append((b, dec(r, -3, 9, 2) if ok else None, dec(r, -12, 18, 1) if ok else None, "yes" if ok else "no",
                     None if ok else "below minimum executable amount (fees > edge)"))
    return table([("budget_usd", "Budget, USD", Rr), ("net_pnl_usd", "Net P&L, USD", Rr), ("net_roi", "Net ROI, %", Rr),
                  ("executable", "Executable", L), ("reason", "Reason", L)], rows)


@fixture("budget.return_chart")
def _(r):
    return bars("budget, USD", "net ROI, %", [(b, None, "not executable") if int(b) < 10 else (b, round(14 - abs(int(b) - 100) / 60 + r.uniform(-2, 2), 1), None) for b in BUDGETS])


@fixture("budget.cost_breakdown")
def _(r):
    rows = [(c, dec(r, 0.01, 0.6, 3), dec(r, 0.2, 3.5, 2)) for c in ["DEX fee", "Priority fee", "Network fee", "Slippage", "Price impact", "Failed tx cost", "Latency drift"]]
    return table([("cost", "Cost item", L), ("per_trade_usd", "Per trade, USD", Rr), ("share_of_gross", "Share of gross, %", Rr)], rows)


@fixture("strategies.list")
def _(r):
    rows = [("mirror-copy", "v3", "paper", "wallet mirror", T % 4), ("momentum-entry", "v1", "draft", "new pools", T % 9), ("baseline-hold", "v1", "paper", "benchmark", T % 15)]
    return table([("strategy", "Strategy", L), ("version", "Version", L), ("stage", "Stage", L), ("class", "Class", L), ("updated", "Updated", L)], rows)


@fixture("strategies.experiments")
def _(r):
    rows = [(f"exp:demo-{i}", r.choice(["mirror-copy v3", "momentum-entry v1"]), r.choice(["replay", "walk-forward", "paper"]), dec(r, -2, 4, 2),
             r.choice(["pass", "fail", None])) for i in range(1, 7)]
    return table([("experiment", "Experiment", L), ("strategy", "Strategy", L), ("stage", "Stage", L), ("net_pnl_sol", "Net P&L, SOL", Rr), ("gate", "Gate", L)], rows)


@fixture("ai.models")
def _(r):
    rows = [("omniroute", "auto", "internal", "ok", "640"), ("deepseek-direct", "deepseek-chat", "confidential", "ok", "910"),
            ("free-pi-cli", "(rotating)", "public", "degraded", "5200"), ("local", "(none)", "confidential", None, None)]
    return table([("provider", "Provider", L), ("model", "Model", L), ("max_class", "Max data class", L), ("health", "Health", L), ("p95_ms", "Latency p95, ms", Rr)], rows)


@fixture("ai.task_routes")
def _(r):
    rows = [("market.overview", "omniroute/auto", "deepseek-direct", "30"), ("wallet.research", "deepseek-direct", "omniroute/auto", "45"),
            ("token.dossier", "deepseek-direct", "omniroute/auto", "45"), ("fraud.explain", "deepseek-direct", None, "60"),
            ("content.draft", "free-pi-cli", "omniroute/auto", "90")]
    return table([("task_key", "Task", L), ("primary", "Primary", L), ("fallback", "Fallback", L), ("timeout_s", "Timeout, s", Rr)], rows)


@fixture("ai.usage")
def _(r):
    return tiles(("Requests", "312", None, "ok", None), ("Success rate", "97.4", "%", "ok", None), ("Fallback rate", "6.1", "%", "ok", None),
                 ("Tokens in / out", "1.9M / 0.3M", None, "ok", None), ("Cost", "0.84", "USD", "ok", "daily cap 5.00"), ("Rate-limit events", "3", None, "warn", None))


@fixture("projects.list")
def _(r):
    return table([("project", "Project", L), ("stage", "Stage", L), ("readiness", "Launch readiness, %", Rr), ("owner", "Owner", L)],
                 [("project:demo-1", "research", "20", "demo"), ("project:demo-2", "content", "55", "demo")])


@fixture("projects.launch_checklist")
def _(r):
    return items(("Narrative & brand", "draft ready", "done", "info", None), ("Tokenomics reviewed", None, "todo", "warn", None),
                 ("Legal review", "required before any public launch", "todo", "bad", None), ("Content calendar", "14 posts drafted", "doing", "info", None))


@fixture("ops.audit_log")
def _(r):
    rows = [(T % (3 * i), r.choice(["admin@demo", "analyst@demo", "system"]), a, e) for i, (a, e) in enumerate([
        ("simulation.started", "simulation_run run:demo-8"), ("ai.route.changed", "ai_task_route wallet.research"),
        ("analytics.job.paused", "analysis_job agent.token_analyst"), ("strategy.version.created", "strategy mirror-copy v3"),
        ("auth.login", "user admin@demo"), ("analytics.run.manual", "analysis_job data.coverage")])]
    return table([("at", "Time", L), ("actor", "Actor", L), ("action", "Action", L), ("entity", "Entity", L)], rows)


@fixture("ops.kill_switch")
def _(r):
    return kv(("Environment", "PAPER"), ("Live execution", "disabled in code (ADR-0008)"), ("Kill switch", "not engaged"),
              ("AI agents", "running"), ("New paper orders", "allowed"), ("Last mode change", None))


@fixture("analytics.jobs")
def _(r):
    cat = json.loads((ROOT / "analytics/v1/jobs.json").read_text())
    rows = []
    for j in cat["jobs"]:
        trig = ", ".join(t["type"] + (f" {t['every_s']}s" if "every_s" in t else f" {t['min_interval_s']}s" if "min_interval_s" in t else "") for t in j["triggers"])
        rows.append((j["key"], j["executor"], trig, str(j["phase"]), "enabled" if j["enabled"] else "not built", None, None))
    return table([("job", "Job", L), ("executor", "Executor", L), ("triggers", "Triggers", L), ("phase", "Phase", Rr), ("state", "State", L),
                  ("last_run", "Last run", L), ("last_status", "Last status", L)], rows)


@fixture("analytics.runs")
def _(r):
    keys = ["ops.outbox_backlog", "data.coverage", "agent.market_analyst", "token.risk_refresh", "wallet.score_recompute", "agent.token_analyst"]
    rows = []
    for i in range(12):
        k = keys[i % len(keys)]
        st = r.choice(["succeeded", "succeeded", "succeeded", "failed", "skipped:budget"])
        rows.append((T % (59 - i * 4), k, r.choice(["schedule", "schedule", "agent_loop", "event", "manual"]), st, f"{r.randint(40, 9000)} ms",
                     dec(r, 0.001, 0.02, 4) if k.startswith("agent.") and st == "succeeded" else None))
    return table([("started", "Started", L), ("job", "Job", L), ("trigger", "Trigger", L), ("status", "Status", L), ("duration", "Duration", Rr), ("cost_usd", "Cost, USD", Rr)], rows)


@fixture("analytics.insights")
def _(r):
    return items(("New-pool rate up 38% vs 24h average", "Driven by one launchpad; median liquidity unchanged. Based on 3 computed facts.", "market_analyst", "info", T % 30),
                 ("token:demo-4: momentum high, safety low", "Deployer history dominates the risk. Not a safety verdict.", "token_analyst", "warn", T % 34),
                 ("wallet:demo-1 edge is latency-bound", "Paper P&L turns negative above +2 s added delay.", "wallet_analyst", "info", T % 41),
                 ("Insight rejected: ungrounded number", "Agent output contained a figure absent from the fact sheet; discarded.", "quality_gate", "bad", T % 44))


@fixture("analytics.budgets")
def _(r):
    return tiles(("Agent runs today", "61", None, "ok", "cap 298"), ("Agent cost today", "0.52", "USD", "ok", "cap 12.00"),
                 ("Deterministic runs today", "1904", None, "ok", None), ("Failed runs 24h", "7", None, "warn", None),
                 ("Paused jobs", "1", None, "warn", "circuit open"), ("Rejected AI outputs", "2", None, "warn", "schema / grounding"))


# F-102: the two mock resources behind the Command Center prototype. They were added to the registry with a
# hand-written fixture and no builder here, so `make fixtures` refused to run and `make verify` could never pass.
# Reproduced verbatim (same rows, same key order) so the generator and the committed fixture agree byte for byte.

@fixture("market.tape")
def _(r):
    rows = [
        ("09:41:12", "MOONCAT · swap buy", "812 SOL bought from the demo-1 pool", "info"),
        ("09:41:07", "FROGZ · liquidity add", "240 SOL added to the demo-2 pool", "info"),
        ("09:40:58", "WIFHAT · swap sell", "96 SOL sold into the demo-3 pool", "info"),
        ("09:40:51", "GIGA · pool created", "initial liquidity 1,200 SOL", "info"),
        ("09:40:44", "BONKERS · swap buy", "430 SOL bought from the demo-4 pool", "info"),
        ("09:40:33", "SOLAPE · swap sell", "268 SOL sold into the demo-5 pool", "warn"),
        ("09:40:21", "TURBO · liquidity remove", "88 SOL removed from the demo-6 pool", "warn"),
        ("09:40:12", "NYAN · swap buy", "1,540 SOL bought from the demo-7 pool", "info"),
        ("09:40:03", "DEGEN · swap buy", "62 SOL bought from the demo-8 pool", "info"),
        ("09:39:55", "SHIBX · swap sell", "310 SOL sold into the demo-9 pool", "info"),
    ]
    return {"items": [{"at": a, "title": t, "body": b, "severity": s, "tag": "onchain"} for (a, t, b, s) in rows]}


@fixture("candidates.pipeline")
def _(r):
    rows = [
        ("Detected", 2, "CATNIP 52 · PEPE2X 47"),
        ("Scored", 2, "MOONCAT 78 · HODLR 61"),
        ("Paper-simulated", 1, "GIGA 84 · run-91c4"),
        ("Watchlist", 1, "NYAN 69 · waiting for depth"),
        ("Rejected", 1, "RUGME 6 · LP pulled"),
    ]
    return bars("pipeline stage", "tokens", [(l, v, n) for (l, v, n) in rows])


def main():
    reg = json.loads((ROOT / "ui/v1/resources.json").read_text())
    missing = sorted(set(reg["resources"]) - set(BUILDERS))
    extra = sorted(set(BUILDERS) - set(reg["resources"]))
    if missing or extra:
        raise SystemExit(f"registry/builders mismatch: missing={missing} extra={extra}")
    OUT.mkdir(parents=True, exist_ok=True)
    for key, spec in sorted(reg["resources"].items()):
        seed = int.from_bytes(key.encode(), "big") % (2 ** 32)
        doc = {"resource": key, "widget": spec["widget"], "data": BUILDERS[key](random.Random(seed))}
        (OUT / spec["fixture"]).write_text(json.dumps(doc, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"wrote {len(reg['resources'])} fixtures to {OUT}")


if __name__ == "__main__":
    main()
