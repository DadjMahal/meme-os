//! R-210 acceptance: the market is procedural and endless. The same (seed, range) gives the same bytes,
//! and a range split in two concatenates to the whole - the property the ingest loop relies on.

use ingestor::scenario::{generate_range, Archetype, Continuum};

fn continuum() -> Continuum {
    Continuum::demo(20261212, 1_700_000_000)
}

fn json(events: &[meme_contracts::MarketEvent]) -> String {
    serde_json::to_string(events).expect("events serialize")
}

#[test]
fn the_same_seed_and_range_give_the_same_bytes() {
    let first = generate_range(&continuum(), 1_700_000_000, 1_700_001_800);
    let second = generate_range(&continuum(), 1_700_000_000, 1_700_001_800);

    assert!(!first.is_empty(), "a 30 minute window must have events");
    assert_eq!(json(&first), json(&second));
}

#[test]
fn a_window_is_the_concatenation_of_its_halves() {
    let c = continuum();
    let (from, mid, to) = (1_700_000_000, 1_700_000_900, 1_700_001_800);

    let whole = generate_range(&c, from, to);

    let mut halves = generate_range(&c, from, mid);
    halves.extend(generate_range(&c, mid, to));

    assert_eq!(json(&whole), json(&halves), "tiling must not change the stream");
}

#[test]
fn new_tokens_keep_appearing() {
    let c = continuum();
    let window = generate_range(&c, 1_700_000_000, 1_700_003_600);

    let mut pools: Vec<&str> = window.iter().filter_map(|e| e.pool_id.as_deref()).collect();
    pools.sort_unstable();
    pools.dedup();

    assert!(
        pools.len() >= 30,
        "30 tokens an hour: expected at least 30 pools in an hour, got {}",
        pools.len()
    );
}

#[test]
fn the_archetype_mix_follows_the_configured_weights() {
    let c = continuum();
    let mut counts = std::collections::HashMap::new();
    for index in 0..400i64 {
        counts
            .entry(format!("{:?}", c.archetype_for(index)))
            .and_modify(|n| *n += 1)
            .or_insert(1usize);
    }

    assert_eq!(counts.len(), 5, "every configured archetype must appear: {counts:?}");
    assert!(counts.get("Organic").copied().unwrap_or(0) > 100, "organic is the biggest share: {counts:?}");
}

#[test]
fn a_token_is_one_market_with_its_own_identity() {
    let c = continuum();
    let window = generate_range(&c, 1_700_000_000, 1_700_000_600);

    for event in &window {
        assert!(event.chain_id == "synthetic-1");
        assert!(event.source_id.starts_with("synthetic:continuum-"), "source: {}", event.source_id);
    }

    let archetypes: Vec<Archetype> = (0..50).map(|i| c.archetype_for(i)).collect();
    assert!(archetypes.windows(2).any(|w| w[0] != w[1]), "archetypes must vary");
}

#[test]
fn the_declared_provides_match_what_the_generator_emits() {
    let c = continuum();
    let window = generate_range(&c, 1_700_000_000, 1_700_001_800);

    let emitted: std::collections::BTreeSet<String> = window
        .iter()
        .map(|e| {
            serde_json::to_value(e.event_type)
                .ok()
                .and_then(|v| v.as_str().map(str::to_string))
                .unwrap_or_default()
        })
        .filter(|s| !s.is_empty())
        .collect();

    let path = pathlib_contracts_path();
    let doc: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(path).expect("sources.json")).expect("json");
    let synthetic = doc["sources"]
        .as_array()
        .expect("sources")
        .iter()
        .find(|s| s["id"] == "synthetic")
        .expect("synthetic source");
    let declared: std::collections::BTreeSet<String> = synthetic["provides"]
        .as_array()
        .expect("provides")
        .iter()
        .map(|v| v.as_str().unwrap_or_default().to_string())
        .collect();

    assert_eq!(declared, emitted, "sources.json must describe the generator honestly");
}

fn pathlib_contracts_path() -> std::path::PathBuf {
    std::path::PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("../../../../contracts/sources/v1/sources.json")
}
