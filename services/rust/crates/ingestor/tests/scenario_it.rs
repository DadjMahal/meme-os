//! R-040 acceptance: the scenario generator is deterministic, keeps pools consistent with the integer
//! cpmm formula, produces the archetypes it promises, and injects the supply defects R-012 must detect.

use std::path::PathBuf;

use ingestor::scenario::{generate, Archetype, PoolSpec, Scenario};
use meme_contracts::{EventType, QualityFlag, Side};

fn fixture(name: &str) -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../../contracts/synth/v1")
        .join(name)
}

fn demo() -> Scenario {
    Scenario::load(&fixture("synth_scenario_demo.json")).expect("demo scenario loads")
}

#[test]
fn the_generator_is_a_pure_function_of_scenario_and_seed() {
    let first = generate(&demo());
    let second = generate(&demo());

    assert!(!first.is_empty(), "the scenario must produce events");
    assert_eq!(
        serde_json::to_string(&first).unwrap(),
        serde_json::to_string(&second).unwrap(),
        "two runs of the same scenario must be byte-identical"
    );
}

#[test]
fn a_different_seed_produces_a_different_market() {
    let mut other = demo();
    other.seed += 1;

    assert_ne!(
        serde_json::to_string(&generate(&demo())).unwrap(),
        serde_json::to_string(&generate(&other)).unwrap(),
        "the seed must actually drive the draws"
    );
}

#[test]
fn synthetic_events_cannot_pretend_to_be_a_real_chain() {
    let scenario = demo();
    let source_id = scenario.source_id();

    for event in generate(&scenario) {
        assert_eq!(
            event.chain_id, "synthetic-1",
            "ADR-0015 п.4: chain_id is synthetic-1"
        );
        assert_eq!(
            event.source_id, source_id,
            "source_id carries scenario and seed"
        );
    }
}

#[test]
fn pools_stay_consistent_with_the_integer_cpmm_formula() {
    let events = generate(&demo());
    // Consistency is per pool, and only for clean events: a delayed snapshot is re-ordered by its observed
    // time on purpose (that is the defect R-012 must detect), so its place in the stream no longer follows
    // the market's own order. Corrections are excluded for the same reason.
    let mut previous: std::collections::HashMap<String, (u128, u128)> =
        std::collections::HashMap::new();

    for event in &events {
        if !event.quality_flags.is_empty() {
            continue;
        }
        let Some(snapshot) = event.liquidity_snapshot.as_ref() else {
            continue;
        };
        let pool = event.pool_id.clone().unwrap_or_default();
        // A rug removes liquidity on purpose: k falls there by design, so it is not a consistency check.
        if pool == "pool:demo-rug" {
            continue;
        }
        let current = (snapshot.reserve_base, snapshot.reserve_quote);

        if let Some(before) = previous.get(&pool).copied() {
            // Constant product with a 30 bps fee can only add to k (fees stay in the pool).
            assert!(
                current.0 * current.1 >= before.0 * before.1,
                "k must never fall on a clean snapshot of {pool}: {before:?} -> {current:?}"
            );
        }
        previous.insert(pool, current);
    }

    assert!(
        !previous.is_empty(),
        "the scenario must produce at least one consistent pool"
    );
}

#[test]
fn the_promised_archetypes_appear_in_the_stream() {
    let scenario = demo();
    let events = generate(&scenario);

    let has = |pool: &str| events.iter().any(|e| e.pool_id.as_deref() == Some(pool));
    assert!(has("pool:demo-organic"), "organic pool");
    assert!(has("pool:demo-pump"), "pump-and-dump pool");
    assert!(has("pool:demo-rug"), "rug pool");
    assert!(has("pool:demo-wash"), "wash ring pool");

    assert!(
        events
            .iter()
            .any(|e| e.wallet_id.as_deref() == Some("wallet:pump-leader")
                && e.side == Some(Side::Sell)),
        "the pump leader must dump"
    );
    assert!(
        events
            .iter()
            .any(|e| matches!(e.event_type, EventType::LiquidityChange)),
        "the rug must pull liquidity"
    );
    assert!(
        events.iter().any(|e| e
            .wallet_id
            .as_deref()
            .unwrap_or("")
            .starts_with("wallet:wash-")),
        "the wash ring must trade"
    );
}

#[test]
fn a_sniper_pool_is_front_loaded() {
    let mut scenario = demo();
    scenario.pools.push(PoolSpec {
        token: "token:demo-sniper".to_string(),
        archetype: Archetype::Sniper,
        reserve_base: 500_000_000_000_000,
        reserve_quote: 300_000_000_000,
        dev_wallet: None,
    });

    let events = generate(&scenario);
    let early_buys = events
        .iter()
        .filter(|e| e.pool_id.as_deref() == Some("pool:demo-sniper"))
        .filter(|e| e.event_type == EventType::Swap && e.side == Some(Side::Buy))
        .filter(|e| {
            e.wallet_id
                .as_deref()
                .is_some_and(|w| w.starts_with("wallet:sniper-"))
        })
        .filter(|e| e.event_time_us < 10_000_000)
        .count();

    assert!(
        early_buys >= 6,
        "a sniper pool buys in its first window (10 s), got {early_buys}"
    );
}

#[test]
fn supply_defects_are_present_for_the_detector() {
    let scenario = demo();
    let events = generate(&scenario);

    // The gap: no observed event inside the declared window.
    let defects = &scenario.supply_defects;
    let gap_from = defects.gap_after_s.unwrap() * 1_000_000;
    let gap_to = gap_from + defects.gap_length_s.unwrap() * 1_000_000;
    assert!(
        events
            .iter()
            .all(|e| !(e.observed_at_us >= gap_from && e.observed_at_us < gap_to)),
        "the declared gap must be empty"
    );

    assert!(
        events
            .iter()
            .any(|e| e.quality_flags.contains(&QualityFlag::Delayed)),
        "late events must be marked"
    );
    assert!(
        events
            .iter()
            .any(|e| e.revision > 0 && e.supersedes_event_id.is_some()),
        "a correction must supersede an earlier event"
    );
}

#[test]
fn the_tiny_scenario_is_short_and_usable_for_tests() {
    let scenario =
        Scenario::load(&fixture("synth_scenario_tiny.json")).expect("tiny scenario loads");
    let events = generate(&scenario);

    assert!(
        scenario.duration_s <= 600,
        "the tiny scenario is 10 virtual minutes"
    );
    assert!(
        events.len() >= 20,
        "it still produces a usable stream: {} events",
        events.len()
    );
    assert!(
        events
            .windows(2)
            .all(|w| w[0].observed_at_us <= w[1].observed_at_us),
        "ordered by observation time"
    );
}
