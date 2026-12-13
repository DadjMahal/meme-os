//! R-040 — the synthetic market scenario generator (ADR-0015).
//!
//! Rules that make the generator trustworthy as a data source:
//!   * a pure function of (scenario, seed, virtual time): it never reads the system clock and never uses a
//!     float — reserves and amounts are `u128`, draws come from the integer `splitmix64` of `sim-core`;
//!   * pools stay consistent with the same integer `cpmm-v1` formula the fill model uses, so a replay of this
//!     stream and a paper fill agree;
//!   * synthetic events cannot pretend to be a real chain: `chain_id = synthetic-1` and
//!     `source_id = synthetic:<scenario>:<seed>` (ADR-0015 п.4);
//!   * the stream is imperfect on purpose (`supply_defects`): gaps, late events and one correction, which R-012
//!     has to detect. A perfect feed would prove nothing about gap detection.

use std::path::Path;

use meme_contracts::{
    derive_event_id, ChainPosition, EventType, Finality, LiquiditySnapshot, MarketEvent,
    QualityFlag, Side,
};
use serde::{Deserialize, Serialize};

pub const SYNTHETIC_CHAIN: &str = "synthetic-1";
const LAG_US: i64 = 200_000;
const PROCESSED_LAG_US: i64 = 3_000;
const FEE_BPS: u32 = 30;

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct Scenario {
    pub name: String,
    pub seed: u64,
    pub duration_s: i64,
    #[serde(default = "default_snapshot")]
    pub snapshot_every_s: i64,
    pub pools: Vec<PoolSpec>,
    #[serde(default)]
    pub supply_defects: Defects,
}

fn default_snapshot() -> i64 {
    15
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct PoolSpec {
    pub token: String,
    pub archetype: Archetype,
    #[serde(with = "dec_str")]
    pub reserve_base: u128,
    #[serde(with = "dec_str")]
    pub reserve_quote: u128,
    #[serde(default)]
    pub dev_wallet: Option<String>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Archetype {
    /// Steady two-sided trading: the control case.
    Organic,
    /// Buys that climb, then one wallet dumps the whole position.
    PumpDump,
    /// Liquidity is pulled near the end; the token is a rug.
    RugPull,
    /// A burst of buys in the first seconds of the pool.
    Sniper,
    /// The same few wallets trade with each other to fake volume.
    WashRing,
}

#[derive(Debug, Clone, Default, Deserialize, Serialize)]
pub struct Defects {
    #[serde(default)]
    pub gap_after_s: Option<i64>,
    #[serde(default)]
    pub gap_length_s: Option<i64>,
    #[serde(default)]
    pub late_count: Option<u32>,
    #[serde(default)]
    pub late_by_s: Option<i64>,
    #[serde(default)]
    pub correction_after_s: Option<i64>,
}

/// `u128` as a decimal string, so a scenario file never loses precision in JSON.
mod dec_str {
    use serde::{Deserialize, Deserializer, Serializer};

    pub fn serialize<S: Serializer>(value: &u128, serializer: S) -> Result<S::Ok, S::Error> {
        serializer.serialize_str(&value.to_string())
    }

    pub fn deserialize<'de, D: Deserializer<'de>>(deserializer: D) -> Result<u128, D::Error> {
        let raw = String::deserialize(deserializer)?;
        raw.parse::<u128>().map_err(serde::de::Error::custom)
    }
}

impl Scenario {
    pub fn load(path: &Path) -> Result<Self, String> {
        let raw =
            std::fs::read_to_string(path).map_err(|e| format!("{}: {}", path.display(), e))?;
        serde_json::from_str(&raw).map_err(|e| format!("{}: {}", path.display(), e))
    }

    /// ADR-0015 п.4: the source id carries the scenario and the seed, so a number can always be traced back.
    pub fn source_id(&self) -> String {
        format!("synthetic:{}:{}", self.name, self.seed)
    }
}

/// Deterministic integer draw in `[0, modulo)`; `modulo == 0` is treated as 1.
fn draw(seed: u64, counter: u64, modulo: u64) -> u64 {
    sim_core::fill::splitmix64(seed ^ sim_core::fill::splitmix64(counter)) % modulo.max(1)
}

/// Exact-in constant-product quote with the 30 bps fee, integer only.
fn quote_in(reserve_in: u128, reserve_out: u128, amount_in: u128) -> u128 {
    if reserve_in == 0 || reserve_out == 0 {
        return 0;
    }
    let fee_bps = FEE_BPS as u128;
    let after_fee = amount_in.saturating_mul(10_000 - fee_bps) / 10_000;
    let numerator = reserve_out.saturating_mul(after_fee);
    numerator / (reserve_in + after_fee)
}

struct Builder<'a> {
    scenario: &'a Scenario,
    events: Vec<MarketEvent>,
    counter: u64,
    next_n: u32,
}

impl<'a> Builder<'a> {
    fn new(scenario: &'a Scenario) -> Self {
        Self {
            scenario,
            events: Vec::new(),
            counter: 0,
            next_n: 0,
        }
    }

    // A scenario row genuinely carries this many fields; splitting it would only move the count.
    #[allow(clippy::too_many_arguments)]
    fn push(
        &mut self,
        pool: &PoolSpec,
        event_type: EventType,
        at_s: i64,
        wallet: Option<&str>,
        side: Option<Side>,
        quantity: Option<u128>,
        quote_amount: Option<u128>,
        reserves: Option<(u128, u128)>,
        supersedes: Option<String>,
        revision: u32,
        flags: Vec<QualityFlag>,
    ) -> String {
        let n = self.next_n;
        self.next_n += 1;
        let source_event_id = n.to_string();
        let source_id = self.scenario.source_id();
        let event_id = derive_event_id(SYNTHETIC_CHAIN, &source_id, &source_event_id, revision);

        self.events.push(MarketEvent {
            schema_version: 1,
            event_id,
            source_id,
            source_event_id,
            revision,
            supersedes_event_id: supersedes,
            event_type,
            finality: Finality::Finalized,
            chain_id: SYNTHETIC_CHAIN.to_string(),
            chain_position: ChainPosition {
                slot: Some(500_000_000 + u64::from(n)),
                block_number: None,
                tx_hash: None,
                instruction_index: None,
                log_index: None,
            },
            event_time_us: at_s * 1_000_000,
            observed_at_us: at_s * 1_000_000 + LAG_US,
            processed_at_us: at_s * 1_000_000 + LAG_US + PROCESSED_LAG_US,
            asset_id: Some(pool.token.clone()),
            pool_id: Some(format!("pool:{}", pool.token.trim_start_matches("token:"))),
            wallet_id: wallet.map(str::to_string),
            side,
            quantity,
            quote_amount,
            fee: None,
            price: None,
            liquidity_snapshot: reserves.map(|(base, quote)| LiquiditySnapshot {
                reserve_base: base,
                reserve_quote: quote,
                fee_bps: FEE_BPS,
            }),
            quality_flags: flags,
            payload_ref: None,
        });

        self.events
            .last()
            .map(|e| e.event_id.clone())
            .unwrap_or_default()
    }

    fn swap(
        &mut self,
        pool: &PoolSpec,
        at_s: i64,
        wallet: &str,
        side: Side,
        amount_quote: u128,
        reserves: &mut (u128, u128),
    ) {
        // The quote side is what a trader spends (buy) or receives (sell); reserves move by the cpmm formula.
        let (base, quote_reserve) = *reserves;
        let (quantity, new_reserves) = match side {
            Side::Buy => {
                let out = quote_in(quote_reserve, base, amount_quote);
                (out, (base - out, quote_reserve + amount_quote))
            }
            Side::Sell => {
                let out = quote_in(base, quote_reserve, amount_quote);
                (amount_quote, (base + amount_quote, quote_reserve - out))
            }
        };
        *reserves = new_reserves;

        self.push(
            pool,
            EventType::Swap,
            at_s,
            Some(wallet),
            Some(side),
            Some(quantity),
            Some(amount_quote),
            None,
            None,
            0,
            Vec::new(),
        );
    }

    fn snapshot(&mut self, pool: &PoolSpec, at_s: i64, reserves: (u128, u128)) {
        self.push(
            pool,
            EventType::PoolSnapshot,
            at_s,
            None,
            None,
            None,
            None,
            Some(reserves),
            None,
            0,
            Vec::new(),
        );
    }
}

/// R-210 (ADR-0030): a market that never ends. A token is born every `3600/tokens_per_hour` seconds and
/// lives `token_lifetime_s`; its archetype is a weighted draw from (seed, index), so the whole market is a
/// pure function of (seed, time range). The stream for [a, c) is exactly [a, b) followed by [b, c), which is
/// what lets the ingestor ask for the next window instead of replaying a finite file.
#[derive(Debug, Clone)]
pub struct Continuum {
    pub name: String,
    pub seed: u64,
    pub epoch_s: i64,
    pub tokens_per_hour: u32,
    pub token_lifetime_s: i64,
    pub snapshot_every_s: i64,
    /// (archetype, weight) - the share of new tokens each archetype gets.
    pub archetypes: Vec<(Archetype, u32)>,
    pub supply_defects: Defects,
}

impl Continuum {
    /// The demo market: 30 tokens an hour, half an hour each, a snapshot a minute. Big enough that a screen
    /// keeps moving, small enough that a range is cheap to generate.
    pub fn demo(seed: u64, epoch_s: i64) -> Self {
        Self {
            name: "continuum".to_string(),
            seed,
            epoch_s,
            // R-211 scale: 60 tokens an hour, an hour each - 1 440 tokens a day, thousands of wallets.
            tokens_per_hour: 60,
            token_lifetime_s: 3_600,
            snapshot_every_s: 45,
            archetypes: vec![
                (Archetype::Organic, 40),
                (Archetype::PumpDump, 20),
                (Archetype::RugPull, 15),
                (Archetype::Sniper, 15),
                (Archetype::WashRing, 10),
            ],
            supply_defects: Defects::default(),
        }
    }

    /// Seconds between two token births.
    pub fn spacing_s(&self) -> i64 {
        (3_600 / self.tokens_per_hour.max(1) as i64).max(1)
    }

    pub fn archetype_for(&self, index: i64) -> Archetype {
        let total: u32 = self.archetypes.iter().map(|(_, w)| *w).sum();
        if total == 0 {
            return Archetype::Organic;
        }
        let mut pick = (draw(self.seed, (index as u64).wrapping_add(1), total as u64) as u32) + 1;
        for (archetype, weight) in &self.archetypes {
            if pick <= *weight {
                return *archetype;
            }
            pick -= weight;
        }
        Archetype::Organic
    }

    fn reserves_for(&self, archetype: Archetype, index: i64) -> (u128, u128) {
        let base = 700_000_000_000_000u128 + draw(self.seed ^ 0x51ed, index as u64, 400) as u128 * 1_000_000_000_000;
        let quote = match archetype {
            Archetype::RugPull => 90_000_000_000u128,
            Archetype::PumpDump => 400_000_000_000u128,
            Archetype::Sniper => 260_000_000_000u128,
            Archetype::WashRing => 200_000_000_000u128,
            Archetype::Organic => 320_000_000_000u128,
        };
        (base, quote + draw(self.seed ^ 0xbeef, index as u64, 60) as u128 * 1_000_000_000)
    }
}

/// Every event whose T0 falls in `[from_s, to_s)`, in one deterministic order. Two calls with the same
/// arguments return the same bytes; splitting the range in two and concatenating gives the same stream.
pub fn generate_range(continuum: &Continuum, from_s: i64, to_s: i64) -> Vec<MarketEvent> {
    let mut out: Vec<MarketEvent> = Vec::new();
    if to_s <= from_s {
        return out;
    }
    let spacing = continuum.spacing_s();
    let lifetime = continuum.token_lifetime_s.max(1);

    // Tokens born before `from_s - lifetime` are already dead when the window opens.
    let first = (from_s - continuum.epoch_s - lifetime).div_euclid(spacing);
    let last = (to_s - continuum.epoch_s).div_euclid(spacing);

    for index in first..=last {
        let birth = continuum.epoch_s + index * spacing;
        if birth >= to_s || birth + lifetime <= from_s {
            continue;
        }
        let archetype = continuum.archetype_for(index);
        let (reserve_base, reserve_quote) = continuum.reserves_for(archetype, index);
        let scenario = Scenario {
            name: format!("{}-{}", continuum.name, index),
            // Each token is its own market: its draws share nothing with the next token's.
            seed: continuum.seed ^ (index as u64).wrapping_mul(0x9E37_79B9_7F4A_7C15),
            duration_s: lifetime,
            snapshot_every_s: continuum.snapshot_every_s,
            pools: vec![PoolSpec {
                token: format!("token:{}-{}", continuum.name, index),
                archetype,
                reserve_base,
                reserve_quote,
                dev_wallet: matches!(archetype, Archetype::RugPull)
                    .then(|| format!("wallet:{}-{}-dev", continuum.name, index)),
            }],
            supply_defects: continuum.supply_defects.clone(),
        };

        let shift_us = birth * 1_000_000;
        let from_us = from_s * 1_000_000;
        let to_us = to_s * 1_000_000;
        for mut event in generate(&scenario) {
            event.event_time_us += shift_us;
            event.observed_at_us += shift_us;
            event.processed_at_us += shift_us;
            if event.event_time_us >= from_us && event.event_time_us < to_us {
                out.push(event);
            }
        }
    }

    out.sort_by(|a, b| a.event_time_us.cmp(&b.event_time_us).then_with(|| a.event_id.cmp(&b.event_id)));
    out
}

/// The whole scenario as a stream, ordered by `observed_at_us` (point-in-time replay depends on it).
pub fn generate(scenario: &Scenario) -> Vec<MarketEvent> {
    let mut builder = Builder::new(scenario);
    let step = scenario.snapshot_every_s.max(1);

    for (index, pool) in scenario.pools.iter().enumerate() {
        let mut reserves = (pool.reserve_base, pool.reserve_quote);
        let seed = scenario.seed ^ (index as u64 + 1);

        let mut at = 0i64;
        while at <= scenario.duration_s {
            // Snapshot first: the state before this window's trades.
            builder.snapshot(pool, at, reserves);

            let trades = match pool.archetype {
                Archetype::Organic => 2,
                Archetype::PumpDump => {
                    if at < scenario.duration_s / 2 {
                        3
                    } else {
                        1
                    }
                }
                Archetype::RugPull => 1,
                Archetype::Sniper => {
                    if at < 5 {
                        6
                    } else {
                        1
                    }
                }
                Archetype::WashRing => 4,
            };

            for t in 0..trades {
                builder.counter += 1;
                let jitter = draw(seed, builder.counter, 4) as i64;
                let trade_at = (at + t as i64 + jitter).min(scenario.duration_s);
                let amount =
                    1_000_000_000u128 + draw(seed, builder.counter + 7, 5) as u128 * 500_000_000;
                builder.counter += 1;

                match pool.archetype {
                    Archetype::Organic => {
                        let side = if draw(seed, builder.counter, 2) == 0 {
                            Side::Buy
                        } else {
                            Side::Sell
                        };
                        // R-211: organic wallets belong to their token. Shared addresses across every pool
                        // would make the whole market look like it has a hundred participants.
                        let wallet = format!(
                            "wallet:{}-{}",
                            scenario.name,
                            draw(seed, builder.counter + 3, 12)
                        );
                        let spend = if side == Side::Sell {
                            amount.saturating_mul(400)
                        } else {
                            amount
                        };
                        builder.swap(pool, trade_at, &wallet, side, spend, &mut reserves);
                    }
                    Archetype::PumpDump => {
                        if at < scenario.duration_s / 2 {
                            builder.swap(
                                pool,
                                trade_at,
                                "wallet:pump-leader",
                                Side::Buy,
                                amount.saturating_mul(4),
                                &mut reserves,
                            );
                        } else {
                            let dump = reserves.0 / 3;
                            builder.swap(
                                pool,
                                trade_at,
                                "wallet:pump-leader",
                                Side::Sell,
                                dump,
                                &mut reserves,
                            );
                        }
                    }
                    Archetype::Sniper => {
                        let wallet =
                            format!("wallet:sniper-{}", draw(seed, builder.counter + 5, 4));
                        builder.swap(
                            pool,
                            trade_at,
                            &wallet,
                            Side::Buy,
                            amount.saturating_mul(2),
                            &mut reserves,
                        );
                    }
                    Archetype::WashRing => {
                        let wallet = format!("wallet:wash-{}", draw(seed, builder.counter + 9, 3));
                        let side = if t % 2 == 0 { Side::Buy } else { Side::Sell };
                        builder.swap(pool, trade_at, &wallet, side, amount, &mut reserves);
                    }
                    Archetype::RugPull => {
                        if at >= scenario.duration_s * 3 / 4 {
                            // The dev wallet pulls the liquidity: reserves collapse, the price with them.
                            let pulled = reserves.1 - reserves.1 / 20;
                            builder.push(
                                pool,
                                EventType::LiquidityChange,
                                trade_at,
                                pool.dev_wallet.as_deref().or(Some("wallet:rug-dev")),
                                Some(Side::Sell),
                                Some(pulled),
                                None,
                                None,
                                None,
                                0,
                                Vec::new(),
                            );
                            reserves.1 -= pulled;
                        }
                    }
                }
            }

            at += step;
        }
    }

    // Supply defects (ADR-0015 п.3): detection is R-012's job, so the generator only produces them.
    let defects = &scenario.supply_defects;
    if let (Some(after), Some(len)) = (defects.gap_after_s, defects.gap_length_s) {
        let from = after * 1_000_000;
        let to = (after + len) * 1_000_000;
        builder
            .events
            .retain(|e| !(e.observed_at_us >= from && e.observed_at_us < to));
    }

    if let (Some(count), Some(delay)) = (defects.late_count, defects.late_by_s) {
        // A late event arrives with T0 in the past but T1 (observed) shifted: R-012 must flag it as delayed.
        for step in 0..count as usize {
            if let Some(index) = builder.events.len().checked_sub(step + 1) {
                builder.events[index]
                    .quality_flags
                    .push(QualityFlag::Delayed);
                builder.events[index].observed_at_us += delay * 1_000_000;
            }
        }
    }

    if let Some(after) = defects.correction_after_s {
        // One corrected fact: a revision that supersedes an earlier snapshot of the same pool. It carries the
        // pool's LATEST reserves: a correction fixes a number, it does not rewind the pool.
        let target = builder.events.iter().position(|e| {
            e.observed_at_us >= after * 1_000_000 && matches!(e.event_type, EventType::PoolSnapshot)
        });

        if let Some(index) = target {
            let original = builder.events[index].clone();
            let latest = builder
                .events
                .iter()
                .rev()
                .find(|e| e.pool_id == original.pool_id && e.liquidity_snapshot.is_some())
                .and_then(|e| e.liquidity_snapshot.clone());

            if let (Some(pool), Some(snapshot)) = (scenario.pools.first().cloned(), latest) {
                builder.push(
                    &pool,
                    EventType::PoolSnapshot,
                    after + 1,
                    None,
                    None,
                    None,
                    None,
                    Some((snapshot.reserve_base, snapshot.reserve_quote)),
                    Some(original.event_id.clone()),
                    1,
                    vec![QualityFlag::Corrected],
                );
            }
        }
    }

    builder.events.sort_by(|a, b| {
        a.observed_at_us
            .cmp(&b.observed_at_us)
            .then_with(|| a.event_id.cmp(&b.event_id))
    });

    builder.events
}
