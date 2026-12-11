//! R-011 — publishing market events into `MARKET_EVENTS`.
//!
//! Contract (`contracts/nats/streams.json`): subject `market.events.v1.<chain>.<type>`, body is the
//! `MarketEvent` itself (no envelope), `Nats-Msg-Id = event_id`. The event id is derived from the source
//! fact, so replaying the same dataset inside the stream's duplicate window must not grow the stream.
//!
//! Backpressure is a bounded channel: the source never blocks the NATS writer, and a slow broker makes the
//! source wait instead of piling events up in memory (R-011 "обмежений канал").

use meme_bus::Bus;
use meme_contracts::MarketEvent;
use tokio::sync::mpsc;

/// One event's subject: `market.events.v1.<chain>.<event_type>`.
pub fn subject_for(event: &MarketEvent) -> String {
    let event_type = serde_json::to_value(event.event_type)
        .ok()
        .and_then(|v| v.as_str().map(str::to_string))
        .unwrap_or_else(|| "unknown".to_string());

    format!("market.events.v1.{}.{}", event.chain_id, event_type)
}

/// The canonical body of a market event: exactly the JSONL line, without the newline.
pub fn body_for(event: &MarketEvent) -> Vec<u8> {
    serde_json::to_vec(event).expect("a MarketEvent always serializes")
}

/// Publish one event, waiting for the stream's ack (G1). Returns the stream sequence, so a caller can
/// see that a duplicate answers with the original one.
pub async fn publish(bus: &Bus, event: &MarketEvent) -> Result<u64, String> {
    bus.publish_seq(&subject_for(event), &event.event_id, &body_for(event))
        .await
}

/// Why a publish run stopped.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Stop {
    /// The source ran out of events (finite replay).
    EndOfSource,
    /// The receiving side closed (shutdown).
    Closed,
}

/// Pump events from a bounded receiver into the bus, one ack at a time.
///
/// Returns how many events were stored. A failed publish is returned as an error instead of being skipped:
/// the caller decides whether to retry the whole batch (the ids make a retry idempotent).
pub async fn run(
    bus: &Bus,
    mut rx: mpsc::Receiver<MarketEvent>,
    mut published: impl FnMut(&MarketEvent),
) -> Result<(usize, Stop), String> {
    let mut count = 0usize;

    loop {
        match rx.recv().await {
            None => return Ok((count, Stop::EndOfSource)),
            Some(event) => {
                publish(bus, &event).await.map_err(|e| {
                    format!(
                        "publish {} ({}): {}",
                        event.source_event_id, event.event_id, e
                    )
                })?;
                count += 1;
                published(&event);
            }
        }
    }
}
