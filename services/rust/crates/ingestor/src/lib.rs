//! ingestor: source adapters -> normalizer -> NATS JetStream (`market.events.v1.<chain>.<type>`).
//!
//! Implementation tasks (docs/tasks/BACKLOG.md):
//!   R-010  `Source` trait + synthetic source (port of services/research/tools/gen_sample_events.py)
//!   R-011  JetStream publisher with `Nats-Msg-Id = event_id` (dedup) and bounded channel (backpressure)
//!   R-012  reconnect / provider failover / gap detection -> `quality_flags: provider_gap`
//!   R-013+ real adapters (RPC WebSocket, GMGN) - blocked on open decisions OD-1..OD-3
//!
//! Invariants every source must keep:
//!   * `observed_at_us` is stamped ONCE, at first receipt, from the system UTC clock
//!     (the synthetic source carries the value baked into the dataset: it is a replay, not a live feed);
//!   * `event_id` = `derive_event_id(..)`; re-delivery of the same fact must produce the same id;
//!   * the hot path never calls Laravel, Python or an AI provider (spec 18.1).

#![allow(dead_code)]

pub mod gaps;
pub mod publisher;
pub mod record;
pub mod run;
pub mod scenario;
pub mod synthetic;

use meme_contracts::MarketEvent;

/// A market data source. Implementations push normalized events into `sink`.
pub trait Source {
    fn name(&self) -> &str;
    fn poll(&mut self, sink: &mut dyn FnMut(MarketEvent)) -> Result<(), String>;
    /// True when the source has nothing left to give (a finite replay). Continuous sources never finish.
    fn finished(&self) -> bool {
        false
    }
}
