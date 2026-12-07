//! Canonical wire contracts shared by all Rust services.
//!
//! Source of truth: `contracts/events/v1/*.schema.json` (repo root). This crate mirrors them.
//! Rules (ADR-0005): amounts are integers in base units, serialized as decimal strings;
//! timestamps are UTC microseconds (`*_us`); enums are snake_case; unknown data is `null`,
//! never `0` (spec 14.2).

use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

pub mod ser {
    //! u128 <-> decimal string (JSON numbers lose precision in PHP/JS).
    pub mod u128_str {
        use serde::{Deserialize, Deserializer, Serializer};
        pub fn serialize<S: Serializer>(v: &u128, s: S) -> Result<S::Ok, S::Error> {
            s.serialize_str(&v.to_string())
        }
        pub fn deserialize<'de, D: Deserializer<'de>>(d: D) -> Result<u128, D::Error> {
            let s = String::deserialize(d)?;
            s.parse::<u128>().map_err(serde::de::Error::custom)
        }
    }
    pub mod opt_u128_str {
        use serde::{Deserialize, Deserializer, Serializer};
        pub fn serialize<S: Serializer>(v: &Option<u128>, s: S) -> Result<S::Ok, S::Error> {
            match v {
                Some(x) => s.serialize_str(&x.to_string()),
                None => s.serialize_none(),
            }
        }
        pub fn deserialize<'de, D: Deserializer<'de>>(d: D) -> Result<Option<u128>, D::Error> {
            match Option::<String>::deserialize(d)? {
                Some(s) => s
                    .parse::<u128>()
                    .map(Some)
                    .map_err(serde::de::Error::custom),
                None => Ok(None),
            }
        }
    }
}

pub const MARKET_EVENT_SCHEMA_VERSION: u32 = 1;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum EventType {
    Swap,
    PoolSnapshot,
    PoolCreated,
    TokenCreated,
    Transfer,
    LiquidityChange,
    Migration,
}

/// Lifecycle of an on-chain fact (spec 4.2: provisional / finalized / corrected after reorg).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Finality {
    Provisional,
    Confirmed,
    Finalized,
    /// This event replaces an earlier one (see `supersedes_event_id`).
    Corrected,
    /// The event was dropped from canonical history (reorg). Never used as market truth.
    Orphaned,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Side {
    Buy,
    Sell,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum QualityFlag {
    Delayed,
    Incomplete,
    Unconfirmed,
    Corrected,
    StaleQuote,
    ProviderGap,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ChainPosition {
    pub slot: Option<u64>,
    pub block_number: Option<u64>,
    pub tx_hash: Option<String>,
    pub instruction_index: Option<u32>,
    pub log_index: Option<u32>,
}

/// Constant-product pool reserves in base units. `base` = the token, `quote` = SOL/stable side.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LiquiditySnapshot {
    #[serde(with = "ser::u128_str")]
    pub reserve_base: u128,
    #[serde(with = "ser::u128_str")]
    pub reserve_quote: u128,
    pub fee_bps: u32,
}

/// Canonical market event v1 (spec 4.2, 17.1).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct MarketEvent {
    pub schema_version: u32,
    /// Deterministic: `derive_event_id(chain_id, source_id, source_event_id, revision)`.
    pub event_id: String,
    pub source_id: String,
    pub source_event_id: String,
    pub revision: u32,
    pub supersedes_event_id: Option<String>,
    pub event_type: EventType,
    pub finality: Finality,
    pub chain_id: String,
    pub chain_position: ChainPosition,
    /// T0 - time claimed by the source (block/slot time).
    pub event_time_us: i64,
    /// T1 - when OUR collector first saw it. Point-in-time logic keys on this, never on T0.
    pub observed_at_us: i64,
    /// T2 - normalization finished.
    pub processed_at_us: i64,
    pub asset_id: Option<String>,
    pub pool_id: Option<String>,
    pub wallet_id: Option<String>,
    pub side: Option<Side>,
    #[serde(default, with = "ser::opt_u128_str")]
    pub quantity: Option<u128>,
    #[serde(default, with = "ser::opt_u128_str")]
    pub quote_amount: Option<u128>,
    #[serde(default, with = "ser::opt_u128_str")]
    pub fee: Option<u128>,
    /// Informational decimal string. Never used in money math.
    pub price: Option<String>,
    pub liquidity_snapshot: Option<LiquiditySnapshot>,
    pub quality_flags: Vec<QualityFlag>,
    /// Pointer to the raw provider payload in object storage.
    pub payload_ref: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AuditContext {
    pub actor_id: Option<String>,
    pub actor_role: Option<String>,
    pub request_id: Option<String>,
}

/// Envelope for every inter-service command/event (spec 3.4).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Envelope<T> {
    pub message_id: String,
    pub message_type: String,
    pub schema_version: u32,
    pub correlation_id: String,
    pub causation_id: Option<String>,
    pub idempotency_key: String,
    /// Commands only: consumers MUST drop the command after this instant.
    pub deadline_us: Option<i64>,
    pub produced_at_us: i64,
    pub producer: String,
    pub audit: Option<AuditContext>,
    pub payload: T,
}

pub fn sha256_hex(bytes: &[u8]) -> String {
    let mut h = Sha256::new();
    h.update(bytes);
    h.finalize()
        .as_slice()
        .iter()
        .map(|b| format!("{:02x}", b))
        .collect()
}

/// Stable id => idempotent ingestion and JetStream dedup (`Nats-Msg-Id` = event_id).
pub fn derive_event_id(
    chain_id: &str,
    source_id: &str,
    source_event_id: &str,
    revision: u32,
) -> String {
    let joined = format!(
        "{}\u{1f}{}\u{1f}{}\u{1f}{}",
        chain_id, source_id, source_event_id, revision
    );
    sha256_hex(joined.as_bytes())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn event_id_is_stable_and_matches_python_fixture_generator() {
        // Same value is asserted in services/research/tests/test_contracts.py
        assert_eq!(
            derive_event_id("solana", "synthetic", "1", 0),
            "1a6f90862be5cc785b7a865e1c937ca5ff1adf0076a3c8fe5f15643d7041bc45"
        );
    }

    #[test]
    fn sample_events_roundtrip() {
        let path = concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../../../contracts/fixtures/market_events_sample.jsonl"
        );
        let text = std::fs::read_to_string(path).expect("fixture");
        let mut n = 0;
        for line in text.lines().filter(|l| !l.trim().is_empty()) {
            let ev: MarketEvent = serde_json::from_str(line).expect("valid MarketEvent");
            assert_eq!(ev.schema_version, MARKET_EVENT_SCHEMA_VERSION);
            assert_eq!(
                ev.event_id,
                derive_event_id(
                    &ev.chain_id,
                    &ev.source_id,
                    &ev.source_event_id,
                    ev.revision
                )
            );
            assert!(
                ev.observed_at_us >= ev.event_time_us && ev.processed_at_us >= ev.observed_at_us
            );
            n += 1;
        }
        assert!(n > 10);
    }
}
