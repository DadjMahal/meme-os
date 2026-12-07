//! Fill model `cpmm-v1` - Rust port of `services/research/memeos_research/fillmodel_ref.py`.
//! Both implementations must agree on `contracts/fixtures/fill_model_v1_vectors.json`.

use meme_contracts::ser::u128_str;
use serde::{Deserialize, Serialize};

pub const MODEL_VERSION: &str = "cpmm-v1";
const BPS: u128 = 10_000;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum FillStatus {
    Filled,
    Partial,
    Rejected,
    Failed,
    NoRoute,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ImpactPolicy {
    Reject,
    Partial,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Order {
    pub order_seq: u64,
    #[serde(with = "u128_str")]
    pub amount_in: u128,
    /// Simulated arrival (T6). The quote is priced HERE, not at signal time (spec 8.1).
    pub arrival_ts_us: i64,
}

/// Pool state oriented for the order direction (in -> out).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Snapshot {
    #[serde(with = "u128_str")]
    pub reserve_in: u128,
    #[serde(with = "u128_str")]
    pub reserve_out: u128,
    pub fee_bps: u32,
    pub snapshot_ts_us: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct FillConfig {
    pub max_quote_age_us: i64,
    #[serde(with = "u128_str")]
    pub min_amount_in: u128,
    pub max_price_impact_bps: u32,
    pub on_impact_exceeded: ImpactPolicy,
    /// Must be <= 10_000 (validated by the caller).
    pub adverse_slippage_bps: u32,
    #[serde(with = "u128_str")]
    pub network_fee_native: u128,
    pub failure_rate_bps: u32,
    pub seed: u64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Outcome {
    pub status: FillStatus,
    pub reject_reason: Option<String>,
    #[serde(with = "u128_str")]
    pub amount_in_used: u128,
    #[serde(with = "u128_str")]
    pub amount_out: u128,
    #[serde(with = "u128_str")]
    pub trading_fee_in: u128,
    #[serde(with = "u128_str")]
    pub adverse_buffer_out: u128,
    pub price_impact_bps: u32,
    #[serde(with = "u128_str")]
    pub network_fee_native: u128,
    pub quote_age_us: Option<i64>,
    pub model_version: String,
}

impl Outcome {
    pub fn terminal(
        status: FillStatus,
        reason: &str,
        age: Option<i64>,
        impact_bps: u32,
        network_fee: u128,
    ) -> Outcome {
        Outcome {
            status,
            reject_reason: Some(reason.to_string()),
            amount_in_used: 0,
            amount_out: 0,
            trading_fee_in: 0,
            adverse_buffer_out: 0,
            price_impact_bps: impact_bps,
            network_fee_native: network_fee,
            quote_age_us: age,
            model_version: MODEL_VERSION.to_string(),
        }
    }
    pub fn rejected(reason: &str, age: Option<i64>, impact_bps: u32) -> Outcome {
        Outcome::terminal(FillStatus::Rejected, reason, age, impact_bps, 0)
    }
}

fn ceil_div(a: u128, b: u128) -> u128 {
    a.div_ceil(b)
}

pub fn splitmix64(x: u64) -> u64 {
    let x = x.wrapping_add(0x9E37_79B9_7F4A_7C15);
    let mut z = x;
    z = (z ^ (z >> 30)).wrapping_mul(0xBF58_476D_1CE4_E5B9);
    z = (z ^ (z >> 27)).wrapping_mul(0x94D0_49BB_1331_11EB);
    z ^ (z >> 31)
}

/// Deterministic draw in [0, 10000). Pure function of (seed, order_seq).
pub fn failure_draw_bps(seed: u64, order_seq: u64) -> u32 {
    (splitmix64(seed ^ splitmix64(order_seq)) % 10_000) as u32
}

struct Quote {
    fee: u128,
    out: u128,
    impact_bps: u128,
}

/// Exact-in constant-product quote. `None` = u128 overflow.
fn cpmm_quote(
    reserve_in: u128,
    reserve_out: u128,
    fee_bps: u128,
    amount_in: u128,
) -> Option<Quote> {
    let fee = ceil_div(amount_in.checked_mul(fee_bps)?, BPS); // fee rounds UP
    if fee >= amount_in {
        return Some(Quote {
            fee,
            out: 0,
            impact_bps: 0,
        });
    }
    let in_net = amount_in - fee;
    let denom = reserve_in.checked_add(in_net)?;
    let out = in_net.checked_mul(reserve_out)? / denom; // out rounds DOWN
    let impact_bps = ceil_div(in_net.checked_mul(BPS)?, denom); // impact rounds UP
    Some(Quote {
        fee,
        out,
        impact_bps,
    })
}

/// Largest (conservative) gross input whose price impact stays <= cap. `None` = overflow.
fn max_amount_in_for_impact(reserve_in: u128, fee_bps: u128, cap_bps: u128) -> Option<u128> {
    if cap_bps >= BPS {
        return Some(u128::MAX);
    }
    let in_net_max = cap_bps.checked_mul(reserve_in)? / (BPS - cap_bps);
    Some(in_net_max.checked_mul(BPS)? / (BPS - fee_bps))
}

enum Priced {
    Reject(&'static str, u128),
    Ok {
        amount: u128,
        fee: u128,
        kept: u128,
        buffer: u128,
        impact: u128,
        partial: bool,
    },
}

/// Steps 5-6 of the reference model. `None` = arithmetic overflow.
fn price(order: &Order, snap: &Snapshot, cfg: &FillConfig) -> Option<Priced> {
    let fee_bps = snap.fee_bps as u128;
    let cap = cfg.max_price_impact_bps as u128;
    let mut amount = order.amount_in;
    let mut q = cpmm_quote(snap.reserve_in, snap.reserve_out, fee_bps, amount)?;
    let mut partial = false;
    if q.impact_bps > cap {
        if cfg.on_impact_exceeded != ImpactPolicy::Partial {
            return Some(Priced::Reject("price_impact", q.impact_bps));
        }
        amount = amount.min(max_amount_in_for_impact(snap.reserve_in, fee_bps, cap)?);
        if amount == 0 || amount < cfg.min_amount_in {
            return Some(Priced::Reject("price_impact", q.impact_bps));
        }
        q = cpmm_quote(snap.reserve_in, snap.reserve_out, fee_bps, amount)?;
        partial = true;
    }
    let keep_bps = BPS.saturating_sub(cfg.adverse_slippage_bps as u128);
    let kept = q.out.checked_mul(keep_bps)? / BPS; // buffer rounds against us
    Some(Priced::Ok {
        amount,
        fee: q.fee,
        kept,
        buffer: q.out - kept,
        impact: q.impact_bps,
        partial,
    })
}

pub fn simulate_fill(order: &Order, snap: Option<&Snapshot>, cfg: &FillConfig) -> Outcome {
    // 1. route availability
    let snap = match snap {
        Some(s) => s,
        None => return Outcome::terminal(FillStatus::NoRoute, "no_snapshot", None, 0, 0),
    };
    let age = order.arrival_ts_us - snap.snapshot_ts_us;
    // 2. look-ahead guard: a snapshot newer than arrival must never be used
    if age < 0 {
        return Outcome::rejected("snapshot_from_future", Some(age), 0);
    }
    // 3. quote freshness
    if age > cfg.max_quote_age_us {
        return Outcome::rejected("stale_quote", Some(age), 0);
    }
    if snap.reserve_in == 0 || snap.reserve_out == 0 || (snap.fee_bps as u128) >= BPS {
        return Outcome::terminal(FillStatus::NoRoute, "empty_pool", Some(age), 0, 0);
    }
    // 4. minimum executable amount - never silently rounded up (spec 15.2)
    if order.amount_in == 0 || order.amount_in < cfg.min_amount_in {
        return Outcome::rejected("below_minimum", Some(age), 0);
    }
    let (amount, fee, kept, buffer, impact, partial) = match price(order, snap, cfg) {
        None => return Outcome::rejected("arithmetic_overflow", Some(age), 0),
        Some(Priced::Reject(reason, impact)) => {
            return Outcome::rejected(reason, Some(age), impact as u32)
        }
        Some(Priced::Ok {
            amount,
            fee,
            kept,
            buffer,
            impact,
            partial,
        }) => (amount, fee, kept, buffer, impact, partial),
    };
    if kept == 0 {
        return Outcome::rejected("dust_output", Some(age), impact as u32);
    }
    // 7. transaction failure: submitted, network fee burned, nothing swapped
    if failure_draw_bps(cfg.seed, order.order_seq) < cfg.failure_rate_bps {
        return Outcome::terminal(
            FillStatus::Failed,
            "tx_failed",
            Some(age),
            impact as u32,
            cfg.network_fee_native,
        );
    }
    Outcome {
        status: if partial {
            FillStatus::Partial
        } else {
            FillStatus::Filled
        },
        reject_reason: None,
        amount_in_used: amount,
        amount_out: kept,
        trading_fee_in: fee,
        adverse_buffer_out: buffer,
        price_impact_bps: impact as u32,
        network_fee_native: cfg.network_fee_native,
        quote_age_us: Some(age),
        model_version: MODEL_VERSION.to_string(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde::Deserialize;

    #[derive(Deserialize)]
    struct Vector {
        name: String,
        order: Order,
        snapshot: Option<Snapshot>,
        config: FillConfig,
        expected: Outcome,
    }
    #[derive(Deserialize)]
    struct Doc {
        model_version: String,
        vectors: Vec<Vector>,
    }

    /// Cross-language determinism gate: Rust must match the Python reference bit-for-bit.
    #[test]
    fn matches_reference_vectors() {
        let path = concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../../../contracts/fixtures/fill_model_v1_vectors.json"
        );
        let doc: Doc = serde_json::from_str(&std::fs::read_to_string(path).expect("vectors file"))
            .expect("vectors json");
        assert_eq!(doc.model_version, MODEL_VERSION);
        assert!(doc.vectors.len() >= 10);
        for v in doc.vectors {
            let got = simulate_fill(&v.order, v.snapshot.as_ref(), &v.config);
            assert_eq!(got, v.expected, "vector {}", v.name);
        }
    }

    #[test]
    fn splitmix_known_value() {
        // Same constants are asserted in services/research/tests/test_contracts.py
        assert_eq!(splitmix64(0), 16294208416658607535);
        assert_eq!(failure_draw_bps(42, 7), 3404);
    }
}
