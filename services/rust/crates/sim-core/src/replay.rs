//! Replay engine `replay-v1` (spec 7.1-7.4, 18.3).
//!
//! Two timelines are kept strictly apart:
//!   * KNOWLEDGE timeline - what the system knew and when: events are delivered to the strategy
//!     at `observed_at_us + added_delay_us` (never at source time T0). The strategy can only read
//!     a `PointInTimeView`, which is built exclusively from already-delivered events.
//!   * MARKET-TRUTH timeline - what the chain actually did: an order submitted now arrives at T6
//!     and is priced against the canonical pool state at T6 (orphaned/superseded events excluded).
//!
//! Known limitations of v1 (tracked in docs/tasks/BACKLOG.md, owner = lead):
//!   L-1 our own fills do not move historical reserves (no self-impact on later quotes);
//!   L-2 single quote asset which is also the fee asset (SOL-quoted pools);
//!   L-3 one position per pool, no partial take-profit bookkeeping.

use std::collections::{BTreeMap, BTreeSet};

use meme_contracts::ser::u128_str;
use meme_contracts::{sha256_hex, EventType, Finality, LiquiditySnapshot, MarketEvent, Side};
use serde::{Deserialize, Serialize};

use crate::fill::{simulate_fill, FillConfig, FillStatus, Order, Outcome, Snapshot, MODEL_VERSION};

pub const ENGINE_VERSION: &str = "replay-v1";

/// Latency sweep profile (spec 7.5). All values in microseconds.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LatencyProfile {
    /// Artificial delay added on top of the real source delay (T1 - T0).
    pub added_delay_us: i64,
    pub decision_us: i64,
    pub risk_us: i64,
    pub submit_us: i64,
    pub inclusion_us: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum StrategySpec {
    MirrorWallet {
        wallet_id: String,
        #[serde(with = "u128_str")]
        order_size_quote: u128,
    },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RunConfig {
    pub run_id: String,
    pub dataset_ref: String,
    pub strategy: StrategySpec,
    pub latency: LatencyProfile,
    pub fill: FillConfig,
    #[serde(with = "u128_str")]
    pub start_cash_quote: u128,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct KnownPool {
    pub snapshot: LiquiditySnapshot,
    pub event_time_us: i64,
    pub known_since_us: i64,
}

/// The ONLY window a strategy has into the world. Do not add accessors that can see the future.
pub struct PointInTimeView<'a> {
    now_us: i64,
    pools: &'a BTreeMap<String, KnownPool>,
    positions: &'a BTreeMap<String, u128>,
    cash_available: u128,
}

impl<'a> PointInTimeView<'a> {
    pub fn now_us(&self) -> i64 {
        self.now_us
    }
    pub fn pool(&self, pool_id: &str) -> Option<&KnownPool> {
        self.pools.get(pool_id)
    }
    pub fn position(&self, pool_id: &str) -> u128 {
        self.positions.get(pool_id).copied().unwrap_or(0)
    }
    pub fn cash_available(&self) -> u128 {
        self.cash_available
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct OrderIntent {
    pub pool_id: String,
    pub side: Side,
    pub amount_in: u128,
    pub reason: String,
}

pub trait Strategy {
    fn on_event(&mut self, view: &PointInTimeView<'_>, event: &MarketEvent) -> Vec<OrderIntent>;
}

/// T0..T6 exactly as defined in spec 7.4.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Timestamps {
    pub t0_us: i64,
    pub t1_us: i64,
    pub t2_us: i64,
    pub t3_us: i64,
    pub t4_us: i64,
    pub t5_us: i64,
    pub t6_us: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PaperOrderRecord {
    pub order_seq: u64,
    pub signal_event_id: String,
    pub pool_id: String,
    pub side: Side,
    #[serde(with = "u128_str")]
    pub amount_in: u128,
    pub reason: String,
    pub ts: Timestamps,
    pub outcome: Outcome,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RunResult {
    pub run_id: String,
    pub engine_version: String,
    pub fill_model_version: String,
    /// sha256 of the canonical RunConfig JSON.
    pub config_fingerprint: String,
    pub events_total: u64,
    pub orders: Vec<PaperOrderRecord>,
    #[serde(with = "u128_str")]
    pub final_cash_quote: u128,
    /// pool_id -> open position in token base units (decimal string).
    pub positions: BTreeMap<String, String>,
    /// fill status -> count.
    pub counters: BTreeMap<String, u64>,
    /// sha256 over (orders, final cash, positions). Same dataset + config => same hash (spec 18.3).
    pub result_hash: String,
}

struct Pending {
    rec_index: usize,
    t6_us: i64,
    order_seq: u64,
    reserved_cash: u128,
    reserved_position: u128,
}

struct State {
    cash: u128,
    positions: BTreeMap<String, u128>,
    known: BTreeMap<String, KnownPool>,
    orders: Vec<PaperOrderRecord>,
    pending: Vec<Pending>,
    next_seq: u64,
}

type Truth<'e> = BTreeMap<&'e str, Vec<(i64, &'e LiquiditySnapshot)>>;

fn status_key(s: FillStatus) -> &'static str {
    match s {
        FillStatus::Filled => "filled",
        FillStatus::Partial => "partial",
        FillStatus::Rejected => "rejected",
        FillStatus::Failed => "failed",
        FillStatus::NoRoute => "no_route",
    }
}

fn build_truth(events: &[MarketEvent]) -> Truth<'_> {
    let superseded: BTreeSet<&str> = events
        .iter()
        .filter_map(|e| e.supersedes_event_id.as_deref())
        .collect();
    let mut tmp: BTreeMap<&str, Vec<(i64, u64, &str, &LiquiditySnapshot)>> = BTreeMap::new();
    for e in events {
        if e.finality == Finality::Orphaned || superseded.contains(e.event_id.as_str()) {
            continue;
        }
        if let (Some(pool), Some(ls)) = (e.pool_id.as_deref(), e.liquidity_snapshot.as_ref()) {
            tmp.entry(pool).or_default().push((
                e.event_time_us,
                e.chain_position.slot.unwrap_or(0),
                e.event_id.as_str(),
                ls,
            ));
        }
    }
    // Canonical order: (event time, slot, event id) - independent of dataset/input order.
    let mut truth: Truth<'_> = BTreeMap::new();
    for (pool, mut v) in tmp {
        v.sort_by(|a, b| (a.0, a.1, a.2).cmp(&(b.0, b.1, b.2)));
        truth.insert(pool, v.into_iter().map(|x| (x.0, x.3)).collect());
    }
    truth
}

fn settle_due(st: &mut State, truth: &Truth<'_>, cfg: &RunConfig, now_us: i64) {
    st.pending.sort_by_key(|p| (p.t6_us, p.order_seq));
    let n = st.pending.partition_point(|p| p.t6_us <= now_us);
    let due: Vec<Pending> = st.pending.drain(..n).collect();
    for p in due {
        let (pool_id, side, amount_in) = {
            let r = &st.orders[p.rec_index];
            (r.pool_id.clone(), r.side, r.amount_in)
        };
        let snap: Option<Snapshot> = truth
            .get(pool_id.as_str())
            .and_then(|v| {
                let k = v.partition_point(|x| x.0 <= p.t6_us);
                if k == 0 {
                    None
                } else {
                    Some(v[k - 1])
                }
            })
            .map(|(ts, ls)| match side {
                Side::Buy => Snapshot {
                    reserve_in: ls.reserve_quote,
                    reserve_out: ls.reserve_base,
                    fee_bps: ls.fee_bps,
                    snapshot_ts_us: ts,
                },
                Side::Sell => Snapshot {
                    reserve_in: ls.reserve_base,
                    reserve_out: ls.reserve_quote,
                    fee_bps: ls.fee_bps,
                    snapshot_ts_us: ts,
                },
            });
        let order = Order {
            order_seq: p.order_seq,
            amount_in,
            arrival_ts_us: p.t6_us,
        };
        let outcome = simulate_fill(&order, snap.as_ref(), &cfg.fill);

        // Release reservations, then apply the real effect of the outcome.
        st.cash = st.cash.saturating_add(p.reserved_cash);
        let pos = st.positions.entry(pool_id).or_insert(0);
        *pos = pos.saturating_add(p.reserved_position);
        st.cash = st.cash.saturating_sub(outcome.network_fee_native);
        match side {
            Side::Buy => {
                st.cash = st.cash.saturating_sub(outcome.amount_in_used);
                *pos = pos.saturating_add(outcome.amount_out);
            }
            Side::Sell => {
                *pos = pos.saturating_sub(outcome.amount_in_used);
                st.cash = st.cash.saturating_add(outcome.amount_out);
            }
        }
        st.orders[p.rec_index].outcome = outcome;
    }
}

fn submit(st: &mut State, cfg: &RunConfig, ev: &MarketEvent, now_us: i64, intent: OrderIntent) {
    let l = &cfg.latency;
    let t3 = now_us + l.decision_us;
    let t4 = t3 + l.risk_us;
    let t5 = t4 + l.submit_us;
    let t6 = t5 + l.inclusion_us;
    let ts = Timestamps {
        t0_us: ev.event_time_us,
        t1_us: ev.observed_at_us,
        t2_us: ev.processed_at_us,
        t3_us: t3,
        t4_us: t4,
        t5_us: t5,
        t6_us: t6,
    };
    let order_seq = st.next_seq;
    st.next_seq += 1;

    let fee = cfg.fill.network_fee_native;
    let (need_cash, need_pos) = match intent.side {
        Side::Buy => (intent.amount_in.saturating_add(fee), 0u128),
        Side::Sell => (fee, intent.amount_in),
    };
    let have_pos = st.positions.get(&intent.pool_id).copied().unwrap_or(0);
    let pre_reject = if st.cash < need_cash {
        Some("insufficient_funds")
    } else if have_pos < need_pos {
        Some("insufficient_position")
    } else {
        None
    };

    let rec_index = st.orders.len();
    st.orders.push(PaperOrderRecord {
        order_seq,
        signal_event_id: ev.event_id.clone(),
        pool_id: intent.pool_id.clone(),
        side: intent.side,
        amount_in: intent.amount_in,
        reason: intent.reason,
        ts,
        // Placeholder; overwritten at settlement unless rejected by the pre-trade check.
        outcome: Outcome::rejected(pre_reject.unwrap_or("pending_settlement"), None, 0),
    });
    if pre_reject.is_some() {
        return;
    }
    // Reserve funds at T4 so that concurrent intents cannot double-spend before T6.
    st.cash -= need_cash;
    if need_pos > 0 {
        if let Some(p) = st.positions.get_mut(&intent.pool_id) {
            *p -= need_pos;
        }
    }
    st.pending.push(Pending {
        rec_index,
        t6_us: t6,
        order_seq,
        reserved_cash: need_cash,
        reserved_position: need_pos,
    });
}

pub fn run_replay(
    events: &[MarketEvent],
    strategy: &mut dyn Strategy,
    cfg: &RunConfig,
) -> RunResult {
    let truth = build_truth(events);

    // Knowledge timeline: order of first observation. Ties are broken by content, never by input order.
    let mut idx: Vec<usize> = (0..events.len()).collect();
    idx.sort_by(|&a, &b| {
        let (ea, eb) = (&events[a], &events[b]);
        (ea.observed_at_us, ea.event_time_us, ea.event_id.as_str()).cmp(&(
            eb.observed_at_us,
            eb.event_time_us,
            eb.event_id.as_str(),
        ))
    });

    let mut st = State {
        cash: cfg.start_cash_quote,
        positions: BTreeMap::new(),
        known: BTreeMap::new(),
        orders: Vec::new(),
        pending: Vec::new(),
        next_seq: 1,
    };

    for &i in &idx {
        let ev = &events[i];
        let now_us = ev.observed_at_us + cfg.latency.added_delay_us;
        settle_due(&mut st, &truth, cfg, now_us);

        if let (Some(pool), Some(ls)) = (ev.pool_id.as_ref(), ev.liquidity_snapshot.as_ref()) {
            let newer = st
                .known
                .get(pool)
                .map(|k| ev.event_time_us >= k.event_time_us)
                .unwrap_or(true);
            if newer {
                st.known.insert(
                    pool.clone(),
                    KnownPool {
                        snapshot: ls.clone(),
                        event_time_us: ev.event_time_us,
                        known_since_us: now_us,
                    },
                );
            }
        }

        let intents = {
            let view = PointInTimeView {
                now_us,
                pools: &st.known,
                positions: &st.positions,
                cash_available: st.cash,
            };
            strategy.on_event(&view, ev)
        };
        for intent in intents {
            submit(&mut st, cfg, ev, now_us, intent);
        }
    }
    settle_due(&mut st, &truth, cfg, i64::MAX);

    let mut counters: BTreeMap<String, u64> = BTreeMap::new();
    for o in &st.orders {
        *counters
            .entry(status_key(o.outcome.status).to_string())
            .or_insert(0) += 1;
    }
    let positions: BTreeMap<String, String> = st
        .positions
        .iter()
        .filter(|(_, v)| **v > 0)
        .map(|(k, v)| (k.clone(), v.to_string()))
        .collect();
    let hash_input =
        serde_json::to_vec(&(&st.orders, st.cash.to_string(), &positions)).expect("serializable");
    let cfg_bytes = serde_json::to_vec(cfg).expect("serializable");

    RunResult {
        run_id: cfg.run_id.clone(),
        engine_version: ENGINE_VERSION.to_string(),
        fill_model_version: MODEL_VERSION.to_string(),
        config_fingerprint: sha256_hex(&cfg_bytes),
        events_total: events.len() as u64,
        orders: st.orders,
        final_cash_quote: st.cash,
        positions,
        counters,
        result_hash: sha256_hex(&hash_input),
    }
}

/// Wallet Copy strategy (spec 7.3, 10.2) - the minimal built-in used for the first vertical slice.
pub struct MirrorWallet {
    pub wallet_id: String,
    pub order_size_quote: u128,
}

impl Strategy for MirrorWallet {
    fn on_event(&mut self, view: &PointInTimeView<'_>, ev: &MarketEvent) -> Vec<OrderIntent> {
        if ev.event_type != EventType::Swap
            || ev.wallet_id.as_deref() != Some(self.wallet_id.as_str())
        {
            return Vec::new();
        }
        let pool = match ev.pool_id.clone() {
            Some(p) => p,
            None => return Vec::new(),
        };
        match ev.side {
            Some(Side::Buy) => vec![OrderIntent {
                pool_id: pool,
                side: Side::Buy,
                amount_in: self.order_size_quote,
                reason: "mirror_buy".to_string(),
            }],
            Some(Side::Sell) => {
                let pos = view.position(&pool);
                if pos == 0 {
                    Vec::new()
                } else {
                    vec![OrderIntent {
                        pool_id: pool,
                        side: Side::Sell,
                        amount_in: pos,
                        reason: "mirror_sell".to_string(),
                    }]
                }
            }
            None => Vec::new(),
        }
    }
}

pub fn build_strategy(spec: &StrategySpec) -> Box<dyn Strategy> {
    match spec {
        StrategySpec::MirrorWallet {
            wallet_id,
            order_size_quote,
        } => Box::new(MirrorWallet {
            wallet_id: wallet_id.clone(),
            order_size_quote: *order_size_quote,
        }),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::fill::ImpactPolicy;
    use meme_contracts::{derive_event_id, ChainPosition, MARKET_EVENT_SCHEMA_VERSION};

    const SEC: i64 = 1_000_000;
    const LAG: i64 = 200_000;

    fn ev(
        n: u64,
        ty: EventType,
        t_us: i64,
        wallet: Option<&str>,
        side: Option<Side>,
        reserves: Option<(u128, u128)>,
    ) -> MarketEvent {
        MarketEvent {
            schema_version: MARKET_EVENT_SCHEMA_VERSION,
            event_id: derive_event_id("solana", "test", &n.to_string(), 0),
            source_id: "test".to_string(),
            source_event_id: n.to_string(),
            revision: 0,
            supersedes_event_id: None,
            event_type: ty,
            finality: Finality::Finalized,
            chain_id: "solana".to_string(),
            chain_position: ChainPosition {
                slot: Some(n),
                block_number: None,
                tx_hash: None,
                instruction_index: None,
                log_index: None,
            },
            event_time_us: t_us,
            observed_at_us: t_us + LAG,
            processed_at_us: t_us + LAG + 3_000,
            asset_id: Some("token:MEME".to_string()),
            pool_id: Some("pool:1".to_string()),
            wallet_id: wallet.map(|w| w.to_string()),
            side,
            quantity: None,
            quote_amount: None,
            fee: None,
            price: None,
            liquidity_snapshot: reserves.map(|(b, q)| LiquiditySnapshot {
                reserve_base: b,
                reserve_quote: q,
                fee_bps: 30,
            }),
            quality_flags: Vec::new(),
            payload_ref: None,
        }
    }

    /// 60 one-second snapshots with a steadily rising price; leader buys at 5.5s, sells at 40.5s.
    fn dataset() -> Vec<MarketEvent> {
        let mut out = Vec::new();
        for s in 0..60u64 {
            let base = 1_000_000_000_000_000u128 - (s as u128) * 5_000_000_000_000;
            let quote = 1_000_000_000_000u128 + (s as u128) * 10_000_000_000;
            out.push(ev(
                s,
                EventType::PoolSnapshot,
                (s as i64) * SEC,
                None,
                None,
                Some((base, quote)),
            ));
        }
        out.push(ev(
            1000,
            EventType::Swap,
            5 * SEC + SEC / 2,
            Some("leader"),
            Some(Side::Buy),
            None,
        ));
        out.push(ev(
            1001,
            EventType::Swap,
            40 * SEC + SEC / 2,
            Some("leader"),
            Some(Side::Sell),
            None,
        ));
        out
    }

    fn config(added_delay_us: i64, start_cash: u128) -> RunConfig {
        RunConfig {
            run_id: "test".to_string(),
            dataset_ref: "inline".to_string(),
            strategy: StrategySpec::MirrorWallet {
                wallet_id: "leader".to_string(),
                order_size_quote: 1_000_000_000,
            },
            latency: LatencyProfile {
                added_delay_us,
                decision_us: 1_000,
                risk_us: 1_000,
                submit_us: 50_000,
                inclusion_us: 400_000,
            },
            fill: FillConfig {
                max_quote_age_us: 2 * SEC,
                min_amount_in: 1_000,
                max_price_impact_bps: 300,
                on_impact_exceeded: ImpactPolicy::Reject,
                adverse_slippage_bps: 50,
                network_fee_native: 5_000,
                failure_rate_bps: 0,
                seed: 1,
            },
            start_cash_quote: start_cash,
        }
    }

    fn run(cfg: &RunConfig, events: &[MarketEvent]) -> RunResult {
        let mut s = build_strategy(&cfg.strategy);
        run_replay(events, s.as_mut(), cfg)
    }

    #[test]
    fn same_dataset_and_config_give_identical_result() {
        let cfg = config(0, 10_000_000_000);
        let mut shuffled = dataset();
        shuffled.reverse(); // input order must not matter
        let a = run(&cfg, &dataset());
        let b = run(&cfg, &shuffled);
        assert_eq!(a.result_hash, b.result_hash);
        assert_eq!(a.orders.len(), 2);
        assert_eq!(a.counters.get("filled"), Some(&2));
        assert!(a.positions.is_empty(), "mirror sell closes the position");
    }

    #[test]
    fn added_delay_changes_the_fill_in_a_rising_market() {
        let early = run(&config(0, 10_000_000_000), &dataset());
        let late = run(&config(10 * SEC, 10_000_000_000), &dataset());
        assert!(late.orders[0].outcome.amount_out < early.orders[0].outcome.amount_out);
        assert_eq!(late.orders[0].ts.t6_us - early.orders[0].ts.t6_us, 10 * SEC);
        assert_ne!(early.result_hash, late.result_hash);
    }

    #[test]
    fn quote_is_taken_at_arrival_not_at_signal() {
        let r = run(&config(0, 10_000_000_000), &dataset());
        let o = &r.orders[0];
        // signal at 5.5s (+0.2s lag) -> arrival ~6.152s -> priced on the 6s snapshot
        assert_eq!(o.ts.t6_us, 5 * SEC + SEC / 2 + LAG + 452_000);
        assert_eq!(o.outcome.quote_age_us, Some(o.ts.t6_us - 6 * SEC));
    }

    #[test]
    fn budget_below_order_size_is_rejected_not_silently_resized() {
        let r = run(&config(0, 1_000_000), &dataset());
        assert_eq!(r.orders[0].outcome.status, FillStatus::Rejected);
        assert_eq!(
            r.orders[0].outcome.reject_reason.as_deref(),
            Some("insufficient_funds")
        );
        assert_eq!(r.final_cash_quote, 1_000_000);
    }

    #[test]
    fn orphaned_snapshot_is_not_market_truth() {
        let mut events = dataset();
        // A bogus snapshot at 6.1s with absurd reserves, later orphaned by a reorg.
        let mut bogus = ev(
            2000,
            EventType::PoolSnapshot,
            6 * SEC + 100_000,
            None,
            None,
            Some((1, 1)),
        );
        bogus.finality = Finality::Orphaned;
        events.push(bogus);
        let clean = run(&config(0, 10_000_000_000), &dataset());
        let with_orphan = run(&config(0, 10_000_000_000), &events);
        assert_eq!(clean.orders[0].outcome, with_orphan.orders[0].outcome);
    }
}
