# baseline-v0 — the first deterministic analytics layer

Block N. Everything here is a **pure function of the rows in `market_events`**: same input, same output, no
randomness, no wall clock, integer arithmetic only (ADR-0005). The research worker computes and writes
`an_metrics` / `an_scores` / `an_clusters` / `an_alerts`; Laravel only reads them (ADR-0018, ADR-0019).

`score_version = "baseline-v0"` is stored on every row: a number without its recipe is not a number.

---

## 1. Wallet metrics (`wallet.score_recompute`)

Input: every `swap` row of one wallet, ordered by `(event_time_us, event_id)`.

### 1.1 Realized P&L, FIFO

For every token the wallet touches, buys push a lot `(quantity, quote_amount)`; a sell consumes lots oldest
first and realizes

```
pnl_lot = sold_quantity * (proceeds_per_unit - lot_cost_per_unit)
proceeds_per_unit = quote_amount * 10^18 / quantity          (integer division)
lot_cost_per_unit = lot_quote   * 10^18 / lot_quantity
```

`realized_pnl_quote` is the sum of `pnl_lot * consumed_quantity / 10^18` over all sells, in the quote asset's
smallest unit (lamports), stored in `an_metrics.metric = realized_pnl_quote`, `scale = quote_lamports`.

Sells with no open lot (an airdrop, a transfer, a dataset that starts mid-history) realize **nothing** and set
`unsupported_sells` on the row's `components`. They are never counted as free profit.

### 1.2 Win rate

A *closed position* is a token whose quantity returns to zero. `win_rate_bps = wins * 10000 / closed`, where a
win is a token with `realized_pnl_quote > 0`. No closed position -> `null`, not 0.

### 1.3 Median hold

For every closed position, hold time is `close_time_us - open_time_us` of the FIFO-consumed lots, weighted by
the quantity consumed. `median_hold_s` is the nearest-rank median of those per-position values (D-022 buckets
the same numbers).

### 1.4 Trades and copyability

`trades` = number of swap rows.

Copyability answers one question: *would a follower that repeats this wallet's buys after
`follow_delay_s` still be ahead by more than `copy_min_edge_bps`?* For every buy at `t` with price
`p0 = quote_amount * 10^18 / quantity`:

```
p1 = price of the first sell of the same token at or after t + follow_delay_s
edge_bps = (p1 - p0) * 10000 / p0
```

`copyability = 100 * hits / buys` where a hit is `edge_bps >= copy_min_edge_bps`; buys with no later sell are
counted in `components.unanswered` and are not hits. Fewer than 5 answered buys -> `null` (a wallet with two
trades has no measurable edge).

Parameters (`docs/analytics/BASELINE-V0.md` is the contract, the catalog carries the same numbers):
`follow_delay_s = 2`, `copy_min_edge_bps = 150`.

### 1.5 Confidence

`confidence = min(100, trades * 100 / 200)`: how much data the numbers rest on, not how good the wallet is.
Fewer than 20 trades -> `low` in `components.confidence_band`.

---

## 2. Token subscores (`token.risk_refresh`)

Three 0..100 scores per token; a component that cannot be measured is `null` and the score is `null` too —
never silently 0.

**Safety** = weighted mean of
- `liquidity_depth` — `min(100, liquidity_sol * 100 / 50)` (50 SOL of quoted reserve is "deep enough"),
- `holder_spread` — `min(100, holders * 100 / 100)`,
- `deployer_history` — `100 - 100 * rugged_tokens / max(1, deployer_tokens)` where "rugged" means the pool's
  quote reserve fell by more than `rug_drop_bps = 5000` within `rug_window_s = 900`.

Weights: 0.4 / 0.3 / 0.3.

**Momentum** = `min(100, volume_1h_quote * 100 / (liquidity_quote + 1))` — turnover, capped. With no liquidity
the score is `null`.

**Quality** = weighted mean of
- `trade_count` — `min(100, trades * 100 / 500)`,
- `holder_growth` — share of holders that appeared in the last hour, scaled to 100,
- `revert_rate` — `100 - share of 1-minute moves that were fully retraced` (a clean series scores higher).

Weights: 0.4 / 0.3 / 0.3.

---

## 3. Fraud clusters (`fraud.graph_refresh`)

Graph: wallets are nodes, an edge means one of

- **shared funding** — the two wallets' first buys are funded by the same `wallet_ref` (a transfer row) or their
  first buys land in the same pool within `funding_window_s = 120` with amounts within 5 %;
- **synchronous buys** — both buy the same token within `sync_window_s = 40`, at least `sync_min_events = 3`
  times.

Clusters are the connected components (union-find, deterministic ordering by first appearance). `cluster_key` is
`cluster:` + the first 16 hex characters of the SHA-256 of the sorted wallet ids, so the same members always
produce the same key. `confidence = min(100, 25 * edges / wallets)`. Components with a single wallet are not
reported.

---

## 4. Alerts (`risk.alerts`)

| rule_key | fires when | severity |
|---|---|---|
| `liquidity_drop` | a pool's quoted reserve falls by more than `alert_liquidity_drop_bps = 3000` from its newest snapshot to the previous one within `alert_window_s = 900` | bad |
| `cluster_concentration` | a cluster of >= 5 wallets holds more than `alert_cluster_share_bps = 2500` of a token's buys in 1 h | warn |
| `deployer_serial_rug` | a deployer has >= 2 rugged tokens | bad |

`dedupe_key = rule_key:subject:window_start`, so re-running a window never duplicates an alert.

---

## 5. Candidates (`candidates.new`, D-030)

Not an alert. A token appears when **all** of these hold in the newest hour: liquidity >=
`candidate_min_liquidity_sol = 20`, volume >= `candidate_min_volume_sol = 5`, holders >=
`candidate_min_holders = 30`, safety >= `candidate_min_safety = 40`. The list says "worth a look", never "buy".

---

## 6. What is deliberately absent

- No ML, no fitted weights, no label-fitting. P-040 measures this layer against hidden labels and is allowed to
  report bad numbers: **low scores are an acceptable result**, a tuned model is not.
- No wall clock: every window comes from the data's own timestamps.
- No rounding to "nice" numbers on the way out: the API serves what was computed, and the UI does the formatting.
