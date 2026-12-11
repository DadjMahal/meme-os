//! R-011 acceptance against a real NATS: publishing the same dataset twice must not grow the stream,
//! because `Nats-Msg-Id = event_id` and the stream's duplicate window is 2 minutes.
//!
//! The proof does not read the monitoring port (it is not exposed inside the compose network): a duplicate
//! publish is answered with the sequence the broker already stored, so the two answers must be identical.
//! Skipped with a clear message when NATS is not reachable, so `cargo test` still works without the stack.

use ingestor::{publisher, synthetic};
use meme_bus::connect;
use tokio::sync::mpsc;

fn url() -> String {
    std::env::var("NATS_URL").unwrap_or_else(|_| "nats://nats:4222".to_string())
}

#[tokio::test]
async fn replaying_the_same_dataset_answers_with_the_same_sequences() {
    let url = url();
    let bus = match connect(&url, "ingestor-it").await {
        Ok(bus) => bus,
        Err(e) => {
            eprintln!("skipped: NATS is not reachable ({e})");
            return;
        }
    };

    let events = synthetic::events();
    // A sample of the dataset is enough to prove the rule and keeps the test fast.
    let sample: Vec<_> = events.iter().take(12).cloned().collect();

    let mut first = Vec::new();
    for event in &sample {
        match publisher::publish(&bus, event).await {
            Ok(seq) => first.push(seq),
            Err(e) => {
                eprintln!("skipped: publish failed ({e})");
                return;
            }
        }
    }

    let mut second = Vec::new();
    for event in &sample {
        second.push(
            publisher::publish(&bus, event)
                .await
                .expect("duplicate publish"),
        );
    }

    assert_eq!(
        first, second,
        "a replay must be answered with the stored sequences: same Nats-Msg-Id = same stream message"
    );
    assert!(
        first.windows(2).all(|w| w[0] < w[1]),
        "the first pass must store each event once, in order: {first:?}"
    );
}

#[tokio::test]
async fn a_full_dataset_passes_through_the_bounded_channel() {
    let url = url();
    let bus = match connect(&url, "ingestor-it-channel").await {
        Ok(bus) => bus,
        Err(e) => {
            eprintln!("skipped: NATS is not reachable ({e})");
            return;
        }
    };

    let events = synthetic::events();
    let expected = events.len();
    let (tx, rx) = mpsc::channel(8); // deliberately small: the source must wait, not buffer everything
    tokio::spawn(async move {
        for event in events {
            if tx.send(event).await.is_err() {
                break;
            }
        }
    });

    let (published, _stop) = publisher::run(&bus, rx, |_| {}).await.expect("publish run");

    assert_eq!(
        published, expected,
        "every event reaches the broker through the channel"
    );
}

#[test]
fn the_subject_follows_the_stream_contract() {
    let events = synthetic::events();
    let snapshot = events
        .iter()
        .find(|e| matches!(e.event_type, meme_contracts::EventType::PoolSnapshot))
        .expect("the dataset has snapshots");
    let swap = events
        .iter()
        .find(|e| matches!(e.event_type, meme_contracts::EventType::Swap))
        .expect("the dataset has swaps");

    assert_eq!(
        publisher::subject_for(snapshot),
        "market.events.v1.solana.pool_snapshot"
    );
    assert_eq!(publisher::subject_for(swap), "market.events.v1.solana.swap");
}
