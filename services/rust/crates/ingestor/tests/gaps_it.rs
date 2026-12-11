//! R-012 acceptance: on a scenario with known defects, every gap is found and nothing else is flagged.

use std::path::PathBuf;

use ingestor::gaps::{annotate, GapConfig};
use ingestor::scenario::{generate, Scenario};
use meme_contracts::QualityFlag;

fn demo() -> Scenario {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../../contracts/synth/v1/synth_scenario_demo.json")
        .canonicalize()
        .expect("demo scenario");
    Scenario::load(&path).expect("demo scenario loads")
}

#[test]
fn the_declared_gap_is_found_and_nothing_else_is_flagged() {
    let scenario = demo();
    let (events, report) = {
        let mut events = generate(&scenario);
        let config = GapConfig {
            cadence_s: scenario.snapshot_every_s,
            // The demo injects one window-sized hole; the tolerance must still call it a gap.
            grace: 1.2,
            late_after_us: 2_000_000,
        };
        let report = annotate(&mut events, config);
        (events, report)
    };

    // The generator removes one window from the stream, and every pool is silent in that window, so each
    // pool sees exactly one gap. One gap window must not be mistaken for one gap in total.
    assert_eq!(
        report.total_gaps(),
        scenario.pools.len() as u32,
        "one gap window per pool, found: {:?}",
        report.gaps
    );
    assert!(
        report.gaps.values().all(|n| *n == 1),
        "no pool may show more than one gap: {:?}",
        report.gaps
    );

    let flagged: Vec<_> = events
        .iter()
        .filter(|e| e.quality_flags.contains(&QualityFlag::ProviderGap))
        .collect();
    assert_eq!(
        flagged.len(),
        scenario.pools.len(),
        "one event per pool carries the gap"
    );

    let gap_from = scenario.supply_defects.gap_after_s.unwrap() * 1_000_000;
    assert!(
        flagged[0].observed_at_us > gap_from,
        "the flag belongs to the first event AFTER the hole, not before it"
    );

    // No false positives: on a clean scenario the same detector flags nothing.
    let mut clean = scenario.clone();
    clean.supply_defects = Default::default();
    let (clean_events, clean_report) = {
        let mut events = generate(&clean);
        let config = GapConfig {
            cadence_s: clean.snapshot_every_s,
            grace: 1.2,
            late_after_us: 2_000_000,
        };
        let report = annotate(&mut events, config);
        (events, report)
    };

    assert_eq!(
        clean_report.total_gaps(),
        0,
        "a clean feed must not invent gaps: {:?}",
        clean_report.gaps
    );
    assert!(
        clean_events
            .iter()
            .all(|e| !e.quality_flags.contains(&QualityFlag::ProviderGap)),
        "no event of a clean feed may carry provider_gap"
    );
}

#[test]
fn late_and_corrected_events_are_reported() {
    let scenario = demo();
    let mut events = generate(&scenario);
    let report = annotate(
        &mut events,
        GapConfig {
            cadence_s: scenario.snapshot_every_s,
            grace: 1.2,
            late_after_us: 2_000_000,
        },
    );

    assert!(report.late > 0, "the scenario marks events as delayed");
    assert_eq!(
        report.corrections, 1,
        "the scenario contains exactly one correction"
    );
    assert!(
        events.iter().any(|e| e.supersedes_event_id.is_some()
            && e.quality_flags.contains(&QualityFlag::Corrected)),
        "a correction must say so"
    );
}

#[test]
fn a_gap_flag_is_never_duplicated() {
    let scenario = demo();
    let mut events = generate(&scenario);
    let config = GapConfig {
        cadence_s: scenario.snapshot_every_s,
        grace: 1.2,
        late_after_us: 2_000_000,
    };

    annotate(&mut events, config);
    annotate(&mut events, config); // a second pass must be idempotent

    for event in &events {
        let gaps = event
            .quality_flags
            .iter()
            .filter(|f| **f == QualityFlag::ProviderGap)
            .count();
        assert!(gaps <= 1, "provider_gap appears {gaps} times on one event");
    }
}
