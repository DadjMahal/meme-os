//! sim-runner command logic (task R-032): bytes in -> events out.
//!
//! No sockets, no async, no clock reads (the caller passes `now_us`). Everything here is testable
//! without NATS. Transport lives in `serve.rs` + the `meme-bus` crate; the engine lives in `sim-core`.
//!
//! LEAD NOTE (patch 003): written without a compiler, from `nats.rs` of branch sprint-02. The event
//! shapes, subjects, idempotency keys and error codes are copied from that file on purpose - keep them.
//! Compile fixes are allowed. `nats.rs` is deleted by R-032; move its two unit tests here.

use std::sync::atomic::{AtomicU64, Ordering};

use meme_contracts::MarketEvent;
use serde::{Deserialize, Serialize};
use sim_core::replay::{build_strategy, run_replay, RunConfig};

/// Error code for a panic inside the engine thread (see `serve.rs`).
pub const ENGINE_PANIC: &str = "internal"; // the only generic code in sim_event.schema.json

/// A start command as published by Laravel: contracts/commands/v1/sim_start.schema.json in an Envelope.
#[derive(Debug, Clone, Deserialize)]
pub struct Envelope {
    pub message_id: String,
    pub correlation_id: String,
    #[allow(dead_code)]
    pub idempotency_key: String,
    #[serde(default)]
    pub deadline_us: Option<i64>,
    pub payload: StartCommand,
}

#[derive(Debug, Clone, Deserialize)]
pub struct StartCommand {
    pub run_id: String,
    // Part of the wire contract (`sim_start.schema.json`); the engine itself only reads the config.
    #[allow(dead_code)]
    pub mode: String,
    pub config: serde_json::Value,
}

/// A message to publish into a stream: `msg_id` is the `Nats-Msg-Id` (idempotency key).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Outgoing {
    pub subject: String,
    pub msg_id: String,
    pub body: Vec<u8>,
}

#[derive(Debug, Clone)]
pub struct Job {
    pub envelope: Envelope,
}

impl Job {
    pub fn run_id(&self) -> &str {
        &self.envelope.payload.run_id
    }
}

/// What to do with a delivery, decided before any work is done.
#[derive(Debug)]
pub enum Admit {
    /// A valid command: publish `accepted`, call `execute`, publish its event, then ack.
    Run { job: Job, accepted: Outgoing },
    /// A valid command that must not run (deadline passed): publish `event`, then ack.
    Reject { event: Outgoing },
    /// Not a command at all. Redelivery cannot help: dead-letter it, then TERM.
    Poison { reason: String },
}

#[derive(Serialize, Clone)]
struct EventPayload {
    run_id: String,
    status: String,
    engine_version: Option<String>,
    fill_model_version: Option<String>,
    config_fingerprint: Option<String>,
    result_hash: Option<String>,
    summary: Option<serde_json::Value>,
    progress: Option<serde_json::Value>,
    error: Option<serde_json::Value>,
}

pub fn admit(raw: &[u8], now_us: i64) -> Admit {
    let envelope: Envelope = match serde_json::from_slice(raw) {
        Ok(e) => e,
        Err(e) => {
            return Admit::Poison {
                reason: format!("invalid_envelope: {}", e),
            }
        }
    };
    // run_id becomes one token of `sim.evt.v1.<run_id>.<status>`.
    if !is_subject_token(&envelope.payload.run_id) {
        return Admit::Poison {
            reason: "invalid_run_id: not a single subject token".to_string(),
        };
    }
    let job = Job { envelope };

    // Deadline first: a command that is too old is not worth a dataset read.
    if let Some(deadline) = job.envelope.deadline_us {
        if deadline < now_us {
            return Admit::Reject {
                event: failed(&job, "deadline_exceeded", "command deadline passed", now_us),
            };
        }
    }

    let accepted = event(
        &job,
        "accepted",
        EventPayload {
            run_id: job.run_id().to_string(),
            status: "accepted".to_string(),
            engine_version: Some("replay-v1".to_string()),
            fill_model_version: Some("cpmm-v1".to_string()),
            config_fingerprint: None,
            result_hash: None,
            summary: None,
            progress: None,
            error: None,
        },
        now_us,
    );
    Admit::Run { job, accepted }
}

/// Run the replay. Blocking and deterministic: the same job gives the same `result_hash` and the same
/// `msg_id`, so a redelivered command repeats the work without duplicating the effect.
/// Always returns exactly one terminal event: `completed` or `failed`.
#[cfg_attr(not(test), allow(dead_code))] // used by the unit tests; serve.rs calls `execute_full`
pub fn execute(job: &Job, dataset_root: &str, now_us: i64) -> Outgoing {
    execute_full(job, dataset_root, now_us, &mut |_| {}).0
}

/// R-030: the terminal event **and** the result behind it. The caller persists the result
/// (`paper_orders`/`paper_fills`, ADR-0019) and publishes the event only after the rows are in place,
/// so the counts in `completed` are the counts in the database.
///
/// `on_loaded` is called once, with the number of events the dataset holds, after the file is read.
pub fn execute_full(
    job: &Job,
    dataset_root: &str,
    now_us: i64,
    on_loaded: &mut dyn FnMut(u64),
) -> (Outgoing, Option<sim_core::replay::RunResult>) {
    match run(job, dataset_root, on_loaded) {
        Ok((payload, result)) => (event(job, "completed", payload, now_us), Some(result)),
        Err((code, message)) => (failed(job, code, &message, now_us), None),
    }
}

/// A `progress` event: the idempotency key carries `events_done`, as the schema prescribes.
pub fn progress(job: &Job, events_done: u64, events_total: u64, now_us: i64) -> Outgoing {
    let run_id = job.run_id();
    let msg_id = format!("sim-evt:{}:progress:{}", run_id, events_done);
    let subject = format!("sim.evt.v1.{}.progress", run_id);
    let body = serde_json::json!({
        "message_id": next_message_id(now_us),
        "message_type": subject,
        "schema_version": 1,
        "correlation_id": job.envelope.correlation_id,
        "causation_id": job.envelope.message_id,
        "idempotency_key": msg_id,
        "deadline_us": null,
        "produced_at_us": now_us,
        "producer": "sim-runner",
        "audit": { "actor_id": null, "actor_role": null, "request_id": job.envelope.correlation_id },
        "payload": EventPayload {
            run_id: run_id.to_string(),
            status: "progress".to_string(),
            engine_version: None,
            fill_model_version: None,
            config_fingerprint: None,
            result_hash: None,
            summary: None,
            progress: Some(serde_json::json!({
                "events_done": events_done,
                "events_total": events_total
            })),
            error: None,
        }
    });
    Outgoing {
        subject,
        msg_id,
        body: serde_json::to_vec(&body).unwrap_or_default(),
    }
}

pub fn failed(job: &Job, code: &str, message: &str, now_us: i64) -> Outgoing {
    event(
        job,
        "failed",
        EventPayload {
            run_id: job.run_id().to_string(),
            status: "failed".to_string(),
            engine_version: None,
            fill_model_version: None,
            config_fingerprint: None,
            result_hash: None,
            summary: None,
            progress: None,
            error: Some(serde_json::json!({ "code": code, "message": message })),
        },
        now_us,
    )
}

fn run(
    job: &Job,
    dataset_root: &str,
    on_loaded: &mut dyn FnMut(u64),
) -> Result<(EventPayload, sim_core::replay::RunResult), (&'static str, String)> {
    let command = &job.envelope.payload;

    // 1. dataset, only inside the allowed roots.
    let dataset_ref = command
        .config
        .get("dataset_ref")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let path = resolve_dataset(dataset_root, dataset_ref)
        .map_err(|code| (code, format!("dataset_ref {}", dataset_ref)))?;

    // 2. exactly the config the planner sent.
    let mut cfg_value = command.config.clone();
    if let Some(obj) = cfg_value.as_object_mut() {
        obj.insert(
            "run_id".to_string(),
            serde_json::Value::String(command.run_id.clone()),
        );
        obj.insert(
            "dataset_ref".to_string(),
            serde_json::Value::String(dataset_ref.to_string()),
        );
    }
    let cfg: RunConfig =
        serde_json::from_value(cfg_value).map_err(|e| ("invalid_config", e.to_string()))?;

    // S-030: a snapshot is immutable, so a run can say which bytes it read. When the command carries a
    // `dataset_hash`, the file must still hash to it — a snapshot that changed underneath a replay is a
    // different dataset, and answering from it would make the two runs incomparable.
    if let Some(expected) = command.config.get("dataset_hash").and_then(|v| v.as_str()) {
        let actual = file_hash(&path).map_err(|e| ("dataset_not_found", e))?;
        if actual != expected {
            return Err((
                "dataset_hash_mismatch",
                format!(
                    "snapshot {} hashes to {}, the command expected {}",
                    dataset_ref, actual, expected
                ),
            ));
        }
    }

    let events = load_events(&path).map_err(|e| ("dataset_not_found", e))?;

    // R-030: the only progress a deterministic single-pass engine can honestly report is the size of
    // the work it just took on. The caller publishes it as a `progress` event.
    on_loaded(events.len() as u64);

    // 3. the engine.
    let mut strategy = build_strategy(&cfg.strategy);
    let result = run_replay(&events, strategy.as_mut(), &cfg);

    let counters = result
        .counters
        .iter()
        .map(|(k, v)| (k.clone(), serde_json::Value::from(*v)))
        .collect::<serde_json::Map<String, serde_json::Value>>();
    let summary = serde_json::json!({
        "events_total": result.events_total,
        "orders_total": result.orders.len(),
        "counters": counters,
        "final_cash_quote": result.final_cash_quote.to_string(),
        "open_positions": result.positions.len()
    });

    let payload = EventPayload {
        run_id: command.run_id.clone(),
        status: "completed".to_string(),
        engine_version: Some(result.engine_version.clone()),
        fill_model_version: Some(result.fill_model_version.clone()),
        config_fingerprint: Some(result.config_fingerprint.clone()),
        result_hash: Some(result.result_hash.clone()),
        summary: Some(summary),
        progress: None,
        error: None,
    };

    Ok((payload, result))
}

fn event(job: &Job, status: &str, payload: EventPayload, now_us: i64) -> Outgoing {
    let run_id = job.run_id();
    let msg_id = format!("sim-evt:{}:{}", run_id, status);
    let subject = format!("sim.evt.v1.{}.{}", run_id, status);
    let body = serde_json::json!({
        "message_id": next_message_id(now_us),
        "message_type": subject,
        "schema_version": 1,
        "correlation_id": job.envelope.correlation_id,
        "causation_id": job.envelope.message_id,
        "idempotency_key": msg_id,
        "deadline_us": null,
        "produced_at_us": now_us,
        "producer": "sim-runner",
        "audit": { "actor_id": null, "actor_role": null, "request_id": job.envelope.correlation_id },
        "payload": payload
    });
    Outgoing {
        subject,
        msg_id,
        body: serde_json::to_vec(&body).unwrap_or_default(),
    }
}

/// Unique per emitted event (not security-relevant). De-duplication never relies on it: the
/// idempotency key `sim-evt:<run_id>:<status>` does that.
fn next_message_id(now_us: i64) -> String {
    static SEQ: AtomicU64 = AtomicU64::new(0);
    format!(
        "sr-{:x}-{:x}-{:x}",
        now_us,
        std::process::id(),
        SEQ.fetch_add(1, Ordering::Relaxed)
    )
}

fn is_subject_token(s: &str) -> bool {
    !s.is_empty()
        && s.len() <= 64
        && s.chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
}

/// Resolve `dataset_ref` inside the two allowed roots (no absolute paths, no `..`).
pub fn resolve_dataset(root: &str, dataset_ref: &str) -> Result<String, &'static str> {
    if dataset_ref.is_empty()
        || dataset_ref.starts_with('/')
        || dataset_ref.starts_with('\\')
        || dataset_ref.contains("..")
        || dataset_ref.contains(':')
    {
        return Err("dataset_ref_rejected");
    }
    let allowed = ["contracts/fixtures/", "data/local/datasets/"];
    if !allowed.iter().any(|prefix| dataset_ref.starts_with(prefix)) {
        return Err("dataset_ref_rejected");
    }
    let path = format!("{}/{}", root.trim_end_matches('/'), dataset_ref);
    if std::fs::metadata(&path).is_err() {
        return Err("dataset_not_found");
    }
    Ok(path)
}

/// SHA-256 of the snapshot's bytes, hex. The same value `DatasetSnapshot` names the file with.
pub fn file_hash(path: &str) -> Result<String, String> {
    use sha2::{Digest, Sha256};

    let bytes = std::fs::read(path).map_err(|e| format!("{}: {}", path, e))?;
    let mut hasher = Sha256::new();
    hasher.update(&bytes);
    Ok(hex::encode(hasher.finalize()))
}

fn load_events(path: &str) -> Result<Vec<MarketEvent>, String> {
    let text = std::fs::read_to_string(path).map_err(|e| format!("{}: {}", path, e))?;
    let mut events = Vec::new();
    for (n, line) in text.lines().enumerate() {
        if line.trim().is_empty() {
            continue;
        }
        events.push(serde_json::from_str(line).map_err(|e| format!("{}:{}: {}", path, n + 1, e))?);
    }
    Ok(events)
}

#[cfg(test)]
mod tests {
    use super::*;

    const RUN: &str = "11111111-1111-4111-8111-111111111111";

    fn command(run_id: &str, deadline: &str, dataset_ref: &str) -> Vec<u8> {
        format!(
            r#"{{"message_id":"m-1","message_type":"sim.cmd.v1.start","correlation_id":"c-1","idempotency_key":"k-1","deadline_us":{},"payload":{{"run_id":"{}","mode":"paper","config":{{"dataset_ref":"{}"}}}}}}"#,
            deadline, run_id, dataset_ref
        )
        .into_bytes()
    }

    fn body(out: &Outgoing) -> serde_json::Value {
        serde_json::from_slice(&out.body).expect("event body is JSON")
    }

    #[test]
    fn garbage_is_poison_not_a_crash() {
        assert!(matches!(admit(b"not json", 0), Admit::Poison { .. }));
        assert!(matches!(admit(b"{}", 0), Admit::Poison { .. }));
        assert!(matches!(
            admit(b"NATS/1.0\r\n\r\n{}", 0),
            Admit::Poison { .. }
        ));
    }

    #[test]
    fn run_id_must_be_one_subject_token() {
        for bad in ["a.b", "a b", "*", ">", ""] {
            assert!(
                matches!(admit(&command(bad, "null", "x"), 0), Admit::Poison { .. }),
                "run_id {:?} must be rejected",
                bad
            );
        }
    }

    #[test]
    fn a_command_past_its_deadline_is_rejected_with_a_failed_event() {
        match admit(&command(RUN, "10", "x"), 11) {
            Admit::Reject { event } => {
                assert_eq!(event.subject, format!("sim.evt.v1.{}.failed", RUN));
                assert_eq!(event.msg_id, format!("sim-evt:{}:failed", RUN));
                assert_eq!(
                    body(&event)["payload"]["error"]["code"],
                    "deadline_exceeded"
                );
            }
            other => panic!("expected Reject, got {:?}", other),
        }
    }

    #[test]
    fn a_valid_command_is_accepted_and_keeps_the_correlation() {
        match admit(&command(RUN, "null", "x"), 5) {
            Admit::Run { job, accepted } => {
                assert_eq!(job.run_id(), RUN);
                assert_eq!(accepted.subject, format!("sim.evt.v1.{}.accepted", RUN));
                assert_eq!(accepted.msg_id, format!("sim-evt:{}:accepted", RUN));
                let b = body(&accepted);
                assert_eq!(b["correlation_id"], "c-1");
                assert_eq!(b["causation_id"], "m-1");
                assert_eq!(b["idempotency_key"], format!("sim-evt:{}:accepted", RUN));
                assert_eq!(b["payload"]["status"], "accepted");
            }
            other => panic!("expected Run, got {:?}", other),
        }
    }

    #[test]
    fn execute_always_returns_one_terminal_event_with_a_stable_idempotency_key() {
        let job = match admit(&command(RUN, "null", "/etc/passwd"), 0) {
            Admit::Run { job, .. } => job,
            other => panic!("expected Run, got {:?}", other),
        };
        let first = execute(&job, "/workspace", 1);
        let second = execute(&job, "/workspace", 2);
        assert_eq!(first.subject, format!("sim.evt.v1.{}.failed", RUN));
        assert_eq!(
            first.msg_id, second.msg_id,
            "a redelivery must reuse the idempotency key"
        );
        assert_eq!(
            body(&first)["payload"]["error"]["code"],
            "dataset_ref_rejected"
        );
        assert_eq!(body(&first)["payload"], body(&second)["payload"]);
    }

    #[test]
    fn dataset_ref_outside_the_allowed_roots_is_rejected() {
        for bad in [
            "/etc/passwd",
            "contracts/fixtures/../../etc/passwd",
            "secrets/keys.json",
            "data/local/datasets/../../../etc/shadow",
            "",
        ] {
            assert!(
                resolve_dataset("/workspace", bad).is_err(),
                "{:?} must be rejected",
                bad
            );
        }
    }
}
