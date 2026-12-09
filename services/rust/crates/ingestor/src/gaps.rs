//! R-012 — gap and revision detection: the feed is allowed to be imperfect, silence about it is not.
//!
//! Detection runs on the stream the ingestor is about to publish, so a downstream reader never has to guess:
//!
//! * **gap** — a pool emits a snapshot on a fixed cadence. A window with no snapshot of that pool longer
//!   than `cadence * grace` is a gap; the first event seen after it carries `provider_gap`, because that is
//!   the moment a consumer notices "something was missing before this".
//! * **late** — the source claims `event_time_us` but we observed it much later; `delayed` marks it.
//! * **correction** — `revision > 0` with `supersedes_event_id`: the earlier event is replaced, not appended.
//!
//! Every threshold is a parameter, so a test can pin it and a live deployment can tune it without touching
//! the logic. The report returned here is what the acceptance test compares with the scenario's own truth.

use std::collections::HashMap;

use meme_contracts::{MarketEvent, QualityFlag};

#[derive(Debug, Clone, Copy)]
pub struct GapConfig {
    /// Snapshot cadence of the pool, in virtual seconds.
    pub cadence_s: i64,
    /// How many cadences may pass without a snapshot before it counts as a gap (1.5 is a safe default:
    /// one missed window is a gap, a slightly late window is not).
    pub grace: f64,
    /// Observed-vs-claimed delay that makes an event "late", in microseconds.
    pub late_after_us: i64,
}

impl Default for GapConfig {
    fn default() -> Self {
        Self {
            cadence_s: 15,
            grace: 1.5,
            late_after_us: 2_000_000,
        }
    }
}

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct GapReport {
    /// Pools that missed at least one window, with how many gaps were found.
    pub gaps: HashMap<String, u32>,
    /// Events marked late.
    pub late: u32,
    /// Events that supersede an earlier one.
    pub corrections: u32,
}

impl GapReport {
    pub fn total_gaps(&self) -> u32 {
        self.gaps.values().sum()
    }
}

/// Annotate the stream in place and report what was found.
///
/// The input is expected in observation order (that is the invariant the generator and the record source
/// both keep). Flags are only ever added, never removed: an event that already says `delayed` keeps it.
pub fn annotate(events: &mut [MarketEvent], config: GapConfig) -> GapReport {
    let mut report = GapReport::default();
    let mut last_snapshot: HashMap<String, i64> = HashMap::new();
    let limit_us = (config.cadence_s as f64 * config.grace * 1_000_000.0) as i64;

    for event in events.iter_mut() {
        // Corrections are recognised by the contract itself, not by a timer.
        if event.revision > 0 && event.supersedes_event_id.is_some() {
            report.corrections += 1;
            if !event.quality_flags.contains(&QualityFlag::Corrected) {
                event.quality_flags.push(QualityFlag::Corrected);
            }
        }

        // A late event is late because the source and our clock disagree, not because the market moved.
        if event.observed_at_us - event.event_time_us > config.late_after_us {
            if !event.quality_flags.contains(&QualityFlag::Delayed) {
                event.quality_flags.push(QualityFlag::Delayed);
            }
            // Counted whether the source already said so or the detector just found it: the report is about
            // the stream, not about who noticed first.
            report.late += 1;
        }

        // Gaps are per pool: another pool's traffic says nothing about this one.
        if let Some(pool) = event.pool_id.clone() {
            let is_snapshot = matches!(event.event_type, meme_contracts::EventType::PoolSnapshot);

            if let Some(previous) = last_snapshot.get(&pool).copied() {
                let delta = event.observed_at_us - previous;
                if delta > limit_us {
                    // The gap belongs to the event that follows it: that is where a reader notices it.
                    if !event.quality_flags.contains(&QualityFlag::ProviderGap) {
                        event.quality_flags.push(QualityFlag::ProviderGap);
                    }
                    *report.gaps.entry(pool.clone()).or_insert(0) += 1;
                }
            }

            if is_snapshot {
                last_snapshot.insert(pool, event.observed_at_us);
            }
        }
    }

    report
}

/// Convenience for a stream that must stay immutable from the caller's side.
pub fn annotated(mut events: Vec<MarketEvent>, config: GapConfig) -> (Vec<MarketEvent>, GapReport) {
    let report = annotate(&mut events, config);
    (events, report)
}
