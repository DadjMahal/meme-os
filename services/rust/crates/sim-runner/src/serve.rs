//! sim-runner NATS mode (task R-032): durable pull consumer -> sim-core -> acknowledged events.
//!
//! LEAD NOTE (patch 003): written without a compiler. Compile fixes are allowed. The order of
//! operations below is the contract (ADR-0023) and must not change:
//!
//!   delivery -> admit -> publish `accepted` (stored) -> run in a blocking thread, sending
//!   "in progress" to JetStream while it runs -> publish the terminal event (stored) -> ACK.
//!
//!   * The command is acked ONLY after its terminal event is stored. If any publish fails, the
//!     command is NAKed and comes back; the replay is deterministic, so repeating it is safe.
//!   * A transient error never ends the process: the loop re-attaches. The process exits only on SIGTERM.
//!   * Poison is dead-lettered first and TERMed second.
//!   * Liveness is not this file's job: a run whose command exhausts `max_deliver` is closed by the
//!     Laravel reaper (task W-033) when its deadline passes.
//!
//! Wiring (main.rs):  `mod command; mod serve;`  and  `"serve" => serve::run()`.

use std::sync::Arc;
use std::time::Duration;

use meme_bus::{Bus, Delivery, Health, StreamExt};

use crate::command::{self, Admit, Outgoing};

const STREAM: &str = "SIM_COMMANDS";
const DURABLE: &str = "sim-runner";
/// contracts/nats/consumers.json: ack_wait_s = 120. Keep this below half of it.
const PROGRESS_EVERY: Duration = Duration::from_secs(30);
const RETRY_LATER: Duration = Duration::from_secs(15);
const REATTACH_AFTER: Duration = Duration::from_secs(2);

pub fn run() -> Result<(), String> {
    tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
        .map_err(|e| e.to_string())?
        .block_on(serve())
}

async fn serve() -> Result<(), String> {
    let url = std::env::var("NATS_URL").unwrap_or_else(|_| "nats://nats:4222".to_string());
    let root = std::env::var("SIM_DATASET_ROOT").unwrap_or_else(|_| "/workspace".to_string());

    let bus = meme_bus::connect(&url, "sim-runner").await?;
    let health = Arc::new(Health::default());
    tokio::spawn(meme_bus::heartbeat_loop(
        bus.clone(),
        "sim-runner",
        health.clone(),
        Duration::from_secs(10),
    ));
    let mut sigterm = tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
        .map_err(|e| e.to_string())?;

    loop {
        let mut deliveries = match bus.deliveries(STREAM, DURABLE).await {
            Ok(d) => d,
            Err(e) => {
                health.set_attached(false);
                eprintln!("sim-runner: not attached ({}), retrying", e);
                tokio::select! {
                    _ = sigterm.recv() => return Ok(()),
                    _ = tokio::time::sleep(REATTACH_AFTER) => continue,
                }
            }
        };
        health.set_attached(true);
        eprintln!("sim-runner serve: attached to {}/{} at {}", STREAM, DURABLE, url);

        loop {
            tokio::select! {
                _ = sigterm.recv() => {
                    eprintln!("sim-runner: SIGTERM between commands, exiting");
                    return Ok(());
                }
                next = deliveries.next() => match next {
                    Some(Ok(msg)) => handle(&bus, &root, msg).await,
                    Some(Err(e)) => {
                        eprintln!("sim-runner: delivery error: {}", e);
                        break;
                    }
                    None => {
                        eprintln!("sim-runner: delivery stream ended");
                        break;
                    }
                },
            }
        }

        health.set_attached(false);
        tokio::time::sleep(REATTACH_AFTER).await;
    }
}

async fn handle(bus: &Bus, dataset_root: &str, msg: Delivery) {
    let delivery_no = meme_bus::delivered_count(&msg);

    match command::admit(&msg.payload, meme_bus::now_us()) {
        Admit::Poison { reason } => {
            let seq = meme_bus::stream_sequence(&msg);
            eprintln!("sim-runner: poison command at seq {}: {}", seq, reason);
            // R-032: give this record the same shape as the dead letters written by `bus:consume`.
            let record = serde_json::json!({
                "reason": reason,
                "stream": STREAM,
                "consumer": DURABLE,
                "stream_sequence": seq,
                "subject": msg.subject.to_string(),
                "payload_utf8": String::from_utf8_lossy(&msg.payload),
            });
            let subject = format!("dlq.{}", msg.subject);
            let id = format!("dlq:{}:{}", DURABLE, seq);
            match bus.publish(&subject, &id, record.to_string().as_bytes()).await {
                Ok(()) => meme_bus::term(&msg).await,
                Err(e) => {
                    eprintln!("sim-runner: dead letter not stored ({}), will retry", e);
                    meme_bus::nak(&msg, RETRY_LATER).await;
                }
            }
        }

        Admit::Reject { event } => finish(bus, &msg, &event).await,

        Admit::Run { job, accepted } => {
            if let Err(e) = bus
                .publish(&accepted.subject, &accepted.msg_id, &accepted.body)
                .await
            {
                eprintln!("sim-runner: `accepted` not stored ({}), command returns", e);
                meme_bus::nak(&msg, RETRY_LATER).await;
                return;
            }

            // The engine is synchronous and CPU-bound: keep it off the async threads, and keep
            // telling JetStream the delivery is alive while it runs.
            let worker_job = job.clone();
            let root = dataset_root.to_string();
            let mut task = tokio::task::spawn_blocking(move || {
                command::execute(&worker_job, &root, meme_bus::now_us())
            });
            let mut tick = tokio::time::interval(PROGRESS_EVERY);
            tick.tick().await; // the first tick fires immediately
            let outcome = loop {
                tokio::select! {
                    res = &mut task => break res,
                    _ = tick.tick() => meme_bus::in_progress(&msg).await,
                }
            };

            let terminal = match outcome {
                Ok(event) => event,
                Err(e) => command::failed(
                    &job,
                    command::ENGINE_PANIC,
                    &e.to_string(),
                    meme_bus::now_us(),
                ),
            };
            eprintln!(
                "sim-runner: run {} -> {} (delivery {})",
                job.run_id(),
                terminal.subject,
                delivery_no
            );
            finish(bus, &msg, &terminal).await;
        }
    }
}

/// Publish the last event of a command and only then acknowledge the command.
async fn finish(bus: &Bus, msg: &Delivery, event: &Outgoing) {
    match bus.publish(&event.subject, &event.msg_id, &event.body).await {
        Ok(()) => {
            if let Err(e) = meme_bus::ack(msg).await {
                // The event is stored; the command will be redelivered and produce the same event
                // (same idempotency key). Harmless, but worth a line in the log.
                eprintln!("sim-runner: ack failed after a stored event: {}", e);
            }
        }
        Err(e) => {
            eprintln!("sim-runner: {} not stored ({}), command returns", event.subject, e);
            meme_bus::nak(msg, RETRY_LATER).await;
        }
    }
}
