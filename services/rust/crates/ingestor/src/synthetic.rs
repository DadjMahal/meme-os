//! R-010 — the synthetic market source: a byte-exact port of
//! `services/research/tools/gen_sample_events.py`.
//!
//! The port is deliberately literal: same constants, same order of insertion, same final sort key
//! (`observed_at_us`, `event_id`). The acceptance is byte equality with
//! `contracts/fixtures/market_events_sample.jsonl`, which only holds if every field and every
//! serialization detail matches, so this file is the reference for the Rust side of the market feed.

use meme_contracts::{
    derive_event_id, ChainPosition, EventType, Finality, LiquiditySnapshot, MarketEvent, Side,
};

/// UTC microseconds of the first event in the dataset.
pub const T0: i64 = 1_796_000_000_000_000;
const SEC: i64 = 1_000_000;
const LAG: i64 = 200_000;
const PROCESSED_LAG: i64 = 3_000;
pub const POOL: &str = "pool:sample-1";
pub const TOKEN: &str = "token:sample-1";
const SCHEMA_VERSION: u32 = 1;

/// Everything that varies between the events of this dataset; the rest of the envelope is constant.
pub struct EventSpec<'a> {
    pub n: u32,
    pub event_type: EventType,
    pub t_us: i64,
    pub wallet: Option<&'a str>,
    pub side: Option<Side>,
    pub reserves: Option<(u128, u128)>,
    pub quantity: Option<u128>,
    pub quote_amount: Option<u128>,
}

impl Default for EventSpec<'_> {
    fn default() -> Self {
        Self {
            n: 0,
            event_type: EventType::Swap,
            t_us: 0,
            wallet: None,
            side: None,
            reserves: None,
            quantity: None,
            quote_amount: None,
        }
    }
}

fn build(spec: EventSpec<'_>) -> MarketEvent {
    let source_event_id = spec.n.to_string();

    MarketEvent {
        schema_version: SCHEMA_VERSION,
        event_id: derive_event_id("solana", "synthetic", &source_event_id, 0),
        source_id: "synthetic".to_string(),
        source_event_id,
        revision: 0,
        supersedes_event_id: None,
        event_type: spec.event_type,
        finality: Finality::Finalized,
        chain_id: "solana".to_string(),
        chain_position: ChainPosition {
            slot: Some(300_000_000 + u64::from(spec.n)),
            block_number: None,
            tx_hash: None,
            instruction_index: None,
            log_index: None,
        },
        event_time_us: T0 + spec.t_us,
        observed_at_us: T0 + spec.t_us + LAG,
        processed_at_us: T0 + spec.t_us + LAG + PROCESSED_LAG,
        asset_id: Some(TOKEN.to_string()),
        pool_id: Some(POOL.to_string()),
        wallet_id: spec.wallet.map(str::to_string),
        side: spec.side,
        quantity: spec.quantity,
        quote_amount: spec.quote_amount,
        fee: None,
        price: None,
        liquidity_snapshot: spec.reserves.map(|(base, quote)| LiquiditySnapshot {
            reserve_base: base,
            reserve_quote: quote,
            fee_bps: 30,
        }),
        quality_flags: Vec::new(),
        payload_ref: None,
    }
}

/// The 124 events of the sample dataset, in the order the Python generator writes them.
pub fn events() -> Vec<MarketEvent> {
    let mut rows: Vec<MarketEvent> = Vec::with_capacity(124);

    // 120 one-second pool snapshots with a rising price.
    for s in 0..120i64 {
        let base = 1_000_000_000_000_000u128 - (s as u128) * 4_000_000_000_000;
        let quote = 1_000_000_000_000u128 + (s as u128) * 8_000_000_000;
        rows.push(build(EventSpec {
            n: s as u32,
            event_type: EventType::PoolSnapshot,
            t_us: s * SEC,
            reserves: Some((base, quote)),
            ..EventSpec::default()
        }));
    }

    // The leader wallet buys early and sells late; two noise swaps in between.
    rows.push(build(EventSpec {
        n: 1000,
        event_type: EventType::Swap,
        t_us: 5 * SEC + SEC / 2,
        wallet: Some("wallet:leader"),
        side: Some(Side::Buy),
        quote_amount: Some(5_000_000_000),
        ..EventSpec::default()
    }));
    rows.push(build(EventSpec {
        n: 1001,
        event_type: EventType::Swap,
        t_us: 20 * SEC + SEC / 4,
        wallet: Some("wallet:noise-1"),
        side: Some(Side::Buy),
        quote_amount: Some(700_000_000),
        ..EventSpec::default()
    }));
    rows.push(build(EventSpec {
        n: 1002,
        event_type: EventType::Swap,
        t_us: 61 * SEC + SEC / 3,
        wallet: Some("wallet:noise-2"),
        side: Some(Side::Sell),
        quantity: Some(900_000_000_000),
        ..EventSpec::default()
    }));
    rows.push(build(EventSpec {
        n: 1003,
        event_type: EventType::Swap,
        t_us: 90 * SEC + SEC / 2,
        wallet: Some("wallet:leader"),
        side: Some(Side::Sell),
        quantity: Some(4_900_000_000_000),
        ..EventSpec::default()
    }));

    rows.sort_by(|a, b| {
        a.observed_at_us
            .cmp(&b.observed_at_us)
            .then_with(|| a.event_id.cmp(&b.event_id))
    });

    rows
}

/// The whole dataset as the canonical JSONL (compact separators, one event per line, trailing newline).
pub fn to_jsonl(events: &[MarketEvent]) -> String {
    let mut out = String::new();
    for event in events {
        out.push_str(&serde_json::to_string(event).expect("a MarketEvent always serializes"));
        out.push('\n');
    }
    out
}

/// A `Source` that replays the deterministic dataset once and then reports end-of-input.
pub struct SyntheticSource {
    events: std::vec::IntoIter<MarketEvent>,
}

impl Default for SyntheticSource {
    fn default() -> Self {
        Self::new()
    }
}

impl SyntheticSource {
    pub fn new() -> Self {
        Self {
            events: events().into_iter(),
        }
    }
}

impl crate::Source for SyntheticSource {
    fn name(&self) -> &str {
        "synthetic"
    }

    fn poll(&mut self, sink: &mut dyn FnMut(MarketEvent)) -> Result<(), String> {
        // One event per poll: the caller decides the pace, which is what the continuous mode needs.
        if let Some(event) = self.events.next() {
            sink(event);
        }

        Ok(())
    }

    fn finished(&self) -> bool {
        self.events.len() == 0
    }
}
