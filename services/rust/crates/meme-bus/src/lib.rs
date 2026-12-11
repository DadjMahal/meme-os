//! meme-bus (task R-033): the only place in the Rust workspace that talks to NATS (ADR-0022).
//!
//! Thin helpers over the official `async-nats` client. There is no wire-protocol code here and there
//! must never be any: connection handling, reconnects, PING/PONG, HMSG parsing, pull requests and
//! publish acknowledgements are the client's job.
//!
//! LEAD NOTE (patch 003): written without a compiler. You may fix what the compiler rejects (imports,
//! signatures of the client version you pin). You may NOT change the four guarantees below - if one of
//! them cannot be kept, that is STOP-3 for the task, with the exact reason.
//!
//!   G1  `Bus::publish` returns Ok only after JetStream stored the message (publish ack received).
//!   G2  Consumption is a durable PULL consumer that this code joins and never creates (ADR-0014).
//!   G3  Nothing here acknowledges a delivery on its own: ack / nak / term are explicit calls made by
//!       the service after its effect is durable.
//!   G4  Telemetry (`sys.health.v1.>`) is the only core publish; losing it is acceptable.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use async_nats::jetstream::consumer::{pull, PullConsumer};
use async_nats::jetstream::{self, AckKind};
use async_nats::{Client, HeaderMap};

pub use futures::StreamExt;

/// One JetStream delivery. `payload` and `subject` are public fields of the underlying message.
pub type Delivery = jetstream::Message;
/// Endless stream of deliveries from a durable pull consumer.
pub type Deliveries = pull::Stream;

const PUBLISH_ATTEMPTS: u32 = 5;

#[derive(Clone)]
pub struct Bus {
    client: Client,
    js: jetstream::Context,
}

/// Connect and keep reconnecting forever (the client does it). The first connection is retried too,
/// so a service started before NATS is ready waits instead of dying.
pub async fn connect(url: &str, name: &str) -> Result<Bus, String> {
    let client = async_nats::ConnectOptions::new()
        .name(name)
        .retry_on_initial_connect()
        .connect(url)
        .await
        .map_err(|e| format!("nats connect {}: {}", url, e))?;
    let js = jetstream::new(client.clone());
    Ok(Bus { client, js })
}

impl Bus {
    /// G1: publish into a stream and wait until the stream confirms it stored the message.
    /// `msg_id` becomes `Nats-Msg-Id`, so a retry inside the stream's duplicate window is a no-op.
    pub async fn publish(&self, subject: &str, msg_id: &str, body: &[u8]) -> Result<(), String> {
        let mut last = String::from("not attempted");
        for attempt in 0..PUBLISH_ATTEMPTS {
            if attempt > 0 {
                tokio::time::sleep(Duration::from_millis(250u64 << attempt.min(5))).await;
            }
            let mut headers = HeaderMap::new();
            headers.insert("Nats-Msg-Id", msg_id);
            match self
                .js
                .publish_with_headers(subject.to_string(), headers, body.to_vec().into())
                .await
            {
                Ok(ack) => match ack.await {
                    Ok(_) => return Ok(()),
                    Err(e) => last = e.to_string(),
                },
                Err(e) => last = e.to_string(),
            }
        }
        Err(format!(
            "publish {} not acknowledged after {} attempts: {}",
            subject, PUBLISH_ATTEMPTS, last
        ))
    }

    /// Same as `publish`, but returns the stream sequence the broker answered with.
    /// A duplicate (same `Nats-Msg-Id` inside the duplicate window) answers with the ORIGINAL sequence,
    /// which is how the ingestor proves that a replay does not add messages.
    pub async fn publish_seq(
        &self,
        subject: &str,
        msg_id: &str,
        body: &[u8],
    ) -> Result<u64, String> {
        let mut headers = HeaderMap::new();
        headers.insert("Nats-Msg-Id", msg_id);
        let ack = self
            .js
            .publish_with_headers(subject.to_string(), headers, body.to_vec().into())
            .await
            .map_err(|e| format!("publish {}: {}", subject, e))?;
        let ack = ack
            .await
            .map_err(|e| format!("publish {} not acknowledged: {}", subject, e))?;

        Ok(ack.sequence)
    }

    /// G4: fire-and-forget core publish. Only for `sys.health.v1.>`.
    pub async fn publish_telemetry(&self, subject: &str, body: Vec<u8>) -> Result<(), String> {
        self.client
            .publish(subject.to_string(), body.into())
            .await
            .map_err(|e| e.to_string())
    }

    /// G2: join the durable pull consumer declared in contracts/nats/consumers.json.
    /// An error here means "nats-init has not run" or "the consumer is not a pull consumer".
    pub async fn deliveries(&self, stream: &str, durable: &str) -> Result<Deliveries, String> {
        let handle = self
            .js
            .get_stream(stream)
            .await
            .map_err(|e| format!("stream {}: {}", stream, e))?;
        let consumer: PullConsumer = handle
            .get_consumer(durable)
            .await
            .map_err(|e| format!("consumer {}/{}: {}", stream, durable, e))?;
        consumer
            .messages()
            .await
            .map_err(|e| format!("consume {}/{}: {}", stream, durable, e))
    }
}

/// How many times JetStream has delivered this message (1 = first delivery).
pub fn delivered_count(msg: &Delivery) -> i64 {
    msg.info().map(|i| i.delivered).unwrap_or(1)
}

/// Position of the message in its stream: a stable identity for dead-letter records.
pub fn stream_sequence(msg: &Delivery) -> u64 {
    msg.info().map(|i| i.stream_sequence).unwrap_or(0)
}

/// The effect is durable: remove the message from the work queue.
pub async fn ack(msg: &Delivery) -> Result<(), String> {
    msg.ack().await.map_err(|e| e.to_string())
}

/// The effect is NOT durable yet: ask for redelivery after `delay`.
pub async fn nak(msg: &Delivery, delay: Duration) {
    if let Err(e) = msg.ack_with(AckKind::Nak(Some(delay))).await {
        eprintln!(
            "meme-bus: nak failed (the message returns after ack_wait anyway): {}",
            e
        );
    }
}

/// Redelivery cannot help (poison): stop delivering. Call only after the dead-letter record is stored.
pub async fn term(msg: &Delivery) {
    if let Err(e) = msg.ack_with(AckKind::Term).await {
        eprintln!("meme-bus: term failed: {}", e);
    }
}

/// Still working: restart the ack_wait timer so the server does not redeliver a healthy long run.
pub async fn in_progress(msg: &Delivery) {
    if let Err(e) = msg.ack_with(AckKind::Progress).await {
        eprintln!("meme-bus: progress ack failed: {}", e);
    }
}

pub fn now_us() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_micros() as i64)
        .unwrap_or(0)
}

/// What the heartbeat is allowed to claim. "ok" means "attached to my consumer and able to work",
/// not merely "the process exists".
#[derive(Default)]
pub struct Health {
    attached: AtomicBool,
}

impl Health {
    pub fn set_attached(&self, attached: bool) {
        self.attached.store(attached, Ordering::Relaxed);
    }

    pub fn status(&self) -> &'static str {
        if self.attached.load(Ordering::Relaxed) {
            "ok"
        } else {
            "degraded"
        }
    }
}

pub fn instance_id(fallback: &str) -> String {
    sanitize_instance(std::env::var("HOSTNAME").ok().as_deref(), fallback)
}

fn sanitize_instance(hostname: Option<&str>, fallback: &str) -> String {
    let cleaned: String = hostname
        .unwrap_or("")
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || *c == '-' || *c == '_')
        .collect();
    if cleaned.is_empty() {
        fallback.to_string()
    } else {
        cleaned
    }
}

/// Runs until the process exits. Spawn it once per service: `tokio::spawn(heartbeat_loop(..))`.
pub async fn heartbeat_loop(bus: Bus, service: &'static str, health: Arc<Health>, every: Duration) {
    let instance = instance_id(service);
    let version = std::env::var("MEMEOS_VERSION").unwrap_or_else(|_| "0.0.0".to_string());
    let subject = format!("sys.health.v1.{}.{}", service, instance);
    let mut tick = tokio::time::interval(every);
    loop {
        tick.tick().await;
        let body = serde_json::json!({
            "service": service,
            "instance": instance,
            "version": version,
            "status": health.status(),
            "at_us": now_us(),
            "details": null
        });
        if let Err(e) = bus
            .publish_telemetry(&subject, body.to_string().into_bytes())
            .await
        {
            eprintln!("meme-bus: heartbeat not sent: {}", e);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn instance_id_is_a_single_subject_token() {
        assert_eq!(sanitize_instance(Some("sim.runner 1*>"), "x"), "simrunner1");
        assert_eq!(sanitize_instance(Some(""), "sim-runner"), "sim-runner");
        assert_eq!(sanitize_instance(None, "sim-runner"), "sim-runner");
    }

    #[test]
    fn health_is_degraded_until_the_consumer_is_attached() {
        let health = Health::default();
        assert_eq!(health.status(), "degraded");
        health.set_attached(true);
        assert_eq!(health.status(), "ok");
        health.set_attached(false);
        assert_eq!(health.status(), "degraded");
    }
}
