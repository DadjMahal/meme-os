//! R-010 acceptance: the Rust source must produce the fixture byte for byte.
//!
//! The comparison is on the whole file, not on a parsed structure: because the canonical JSONL is what the
//! replay, the PHP consumer and the Python research tools all read, a single differing byte (field order,
//! number shape, trailing newline) would silently fork the truth.

use std::path::PathBuf;

fn fixture_path() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../../contracts/fixtures/market_events_sample.jsonl")
        .canonicalize()
        .expect("the canonical sample dataset must exist in contracts/fixtures")
}

#[test]
fn the_synthetic_source_matches_the_canonical_dataset_byte_for_byte() {
    let expected = std::fs::read_to_string(fixture_path()).expect("fixture is readable");
    let actual = ingestor::synthetic::to_jsonl(&ingestor::synthetic::events());

    assert_eq!(
        expected.len(),
        actual.len(),
        "byte length differs: fixture {} vs generated {}",
        expected.len(),
        actual.len()
    );
    assert_eq!(
        expected, actual,
        "the Rust source diverges from contracts/fixtures/market_events_sample.jsonl"
    );
}

#[test]
fn every_event_id_is_derived_from_the_source_fact() {
    let events = ingestor::synthetic::events();

    assert_eq!(events.len(), 124, "the sample dataset has 124 events");
    for (index, event) in events.iter().enumerate() {
        let expected = meme_contracts::derive_event_id(
            "solana",
            "synthetic",
            &event.source_event_id,
            event.revision,
        );
        assert_eq!(
            event.event_id, expected,
            "event {index} has a hand-written id"
        );
    }
}

#[test]
fn the_dataset_is_ordered_by_observation_time() {
    let events = ingestor::synthetic::events();
    let mut previous = i64::MIN;

    for event in &events {
        assert!(
            event.observed_at_us >= previous,
            "events must be ordered by observed_at_us (point-in-time replay depends on it)"
        );
        previous = event.observed_at_us;
    }
}
