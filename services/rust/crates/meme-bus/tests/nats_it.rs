//! R-033 integration tests against a real NATS from docker compose (`make rust-it`).
//!
//! They cover the acceptance points from SPRINT-02:
//!   a. `publish` Ok -> the message is in the stream; the same `msg_id` twice does not add a row;
//!   b. `publish` into a subject no stream covers -> Err in bounded time, no hang;
//!   c. a server that is not there -> `publish` returns Err in bounded time (the client keeps trying in
//!      the background, a service may start before NATS), and a working bus keeps publishing.
//!
//! Tests are skipped (not failed) when NATS is unreachable, so `cargo test` stays usable offline.

use std::time::{Duration, Instant};

fn nats_url() -> String {
    std::env::var("NATS_URL").unwrap_or_else(|_| "nats://nats:4222".to_string())
}

fn unique(prefix: &str) -> String {
    // No rand: the process id and the clock are enough for a test-only identifier.
    let nanos = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_nanos())
        .unwrap_or(0);
    format!("{}-{}-{}", prefix, std::process::id(), nanos)
}

async fn stream_messages(stream: &str) -> u64 {
    let client = async_nats::connect(nats_url()).await.expect("connect");
    let js = async_nats::jetstream::new(client);
    js.get_stream(stream)
        .await
        .expect("stream")
        .info()
        .await
        .expect("stream info")
        .state
        .messages
}

#[tokio::test]
async fn g1_publish_is_acknowledged_and_deduplicated() {
    let Ok(bus) = meme_bus::connect(&nats_url(), "meme-bus-it").await else {
        eprintln!("SKIP: NATS is not reachable at {}", nats_url());
        return;
    };

    let id = unique("it");
    let subject = format!("sim.evt.v1.{}.accepted", id);
    let body = br#"{"probe":"r-033"}"#;

    bus.publish(&subject, &id, body)
        .await
        .expect("first publish");
    let after_first = stream_messages("SIM_EVENTS").await;

    // Same Nats-Msg-Id inside the duplicate window: the stream must not grow.
    bus.publish(&subject, &id, body)
        .await
        .expect("second publish");
    let after_second = stream_messages("SIM_EVENTS").await;

    assert_eq!(
        after_first, after_second,
        "a repeated msg_id must not add a message to the stream"
    );
    assert!(after_first > 0, "the stream must not be empty");
}

#[tokio::test]
async fn g1_publish_without_a_stream_fails_quickly() {
    let Ok(bus) = meme_bus::connect(&nats_url(), "meme-bus-it").await else {
        eprintln!("SKIP: NATS is not reachable at {}", nats_url());
        return;
    };

    let subject = format!("no.stream.covers.this.{}", unique("it"));
    let started = Instant::now();
    let result = bus.publish(&subject, &unique("id"), b"{}").await;
    let elapsed = started.elapsed();

    assert!(result.is_err(), "publishing outside any stream must fail");
    assert!(
        elapsed < Duration::from_secs(60),
        "the failure must be bounded, took {:?}",
        elapsed
    );
}

#[tokio::test]
async fn g1_missing_server_fails_the_publish_but_not_the_process() {
    // Connection is lazy on purpose (a service may start before NATS), so the failure surfaces on the
    // first publish - and it must be bounded, not an eternal hang.
    let bad = meme_bus::connect("nats://127.0.0.1:1", "meme-bus-it-bad").await;
    if let Ok(bad) = bad {
        let started = Instant::now();
        let result = bad
            .publish("sim.evt.v1.it.probe", &unique("id"), b"{}")
            .await;
        assert!(
            result.is_err(),
            "publishing to a server that is not there must fail"
        );
        assert!(
            started.elapsed() < Duration::from_secs(60),
            "the failure must be bounded, took {:?}",
            started.elapsed()
        );
    }

    // The process is alive and a working bus still publishes: nothing to restart.
    let Ok(bus) = meme_bus::connect(&nats_url(), "meme-bus-it").await else {
        eprintln!("SKIP: NATS is not reachable at {}", nats_url());
        return;
    };
    let id = unique("it");
    bus.publish(&format!("sim.evt.v1.{}.accepted", id), &id, b"{}")
        .await
        .expect("publish after a failed connection elsewhere");
}
