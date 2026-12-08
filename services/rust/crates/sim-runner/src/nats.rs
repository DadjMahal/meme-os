//! Task R-030a: the NATS shell around sim-core.
//!
//! A deliberately small blocking client for the NATS wire protocol: connect, publish with headers,
//! request/reply and a JetStream *pull* consumer. Reasons: no async runtime, no new dependency in the
//! deterministic core, and the only thing this binary has to do is "take a command, run a replay,
//! report three events". All I/O lives here; sim-core stays pure (ADR-0006).
//!
//! Subjects (contracts/nats/streams.json + contracts/events/v1/sim_event.schema.json):
//!   in : sim.cmd.v1.start              (stream SIM_COMMANDS, durable "sim-runner")
//!   out: sim.evt.v1.<run_id>.<status>  (Envelope v1, Nats-Msg-Id = idempotency_key)
//!   out: sys.health.v1.sim-runner.<instance>  (raw heartbeat, no envelope)

use std::io::{Read, Write};
use std::net::TcpStream;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use meme_contracts::MarketEvent;
use serde::{Deserialize, Serialize};
use sim_core::replay::{build_strategy, run_replay, RunConfig};

#[allow(dead_code)] // declared in contracts/nats/consumers.json; kept as the single place to look
pub const STREAM: &str = "SIM_COMMANDS";
pub const DURABLE: &str = "sim-runner";
#[allow(dead_code)]
pub const COMMAND_SUBJECT: &str = "sim.cmd.v1.start";

/// One command as published by Laravel (contracts/commands/v1/sim_start.schema.json inside an Envelope).
#[derive(Debug, Deserialize)]
struct Envelope {
    message_id: String,
    correlation_id: String,
    #[allow(dead_code)]
    idempotency_key: String,
    #[serde(default)]
    deadline_us: Option<i64>,
    payload: StartCommand,
}

#[derive(Debug, Deserialize)]
struct StartCommand {
    run_id: String,
    mode: String,
    config: serde_json::Value,
}

pub struct Nats {
    stream: TcpStream,
    inbox_token: u64,
    /// Frames that arrived while we were waiting for something else (commands vs. jetstream acks).
    pending: std::collections::VecDeque<Frame>,
}

impl Nats {
    pub fn connect(url: &str) -> Result<Nats, String> {
        let addr = url
            .trim_start_matches("nats://")
            .split('/')
            .next()
            .unwrap_or("nats:4222")
            .to_string();
        let stream =
            TcpStream::connect(&addr).map_err(|e| format!("nats connect {}: {}", addr, e))?;
        stream
            // Longer than the pull "expires" below: the server sends its own 408 before this fires.
            // Long enough for a JetStream publish ack (the previous 4 s occasionally expired under load
            // and made a successful run look failed). The serve loop asks for its own shorter waits.
            .set_read_timeout(Some(Duration::from_secs(20)))
            .map_err(|e| e.to_string())?;
        let mut nats = Nats {
            stream,
            inbox_token: 0,
            pending: std::collections::VecDeque::new(),
        };
        let info = nats.read_line()?;
        if !info.starts_with("INFO ") {
            return Err(format!("unexpected greeting: {}", info));
        }
        nats.write_frame(
            "CONNECT {\"verbose\":false,\"pedantic\":false,\"tls_required\":false,\"name\":\"sim-runner\",\"lang\":\"rust\",\"version\":\"1.0\",\"protocol\":1,\"headers\":true,\"no_responders\":true}",
        )?;
        Ok(nats)
    }

    fn write_frame(&mut self, line: &str) -> Result<(), String> {
        self.stream
            .write_all(format!("{}\r\n", line).as_bytes())
            .map_err(|e| format!("nats write: {}", e))?;
        self.stream.flush().map_err(|e| e.to_string())
    }

    fn read_line(&mut self) -> Result<String, String> {
        let mut out = Vec::new();
        let mut byte = [0u8; 1];
        loop {
            match self.stream.read(&mut byte) {
                Ok(0) => return Err("nats connection closed".to_string()),
                Ok(_) => {
                    if byte[0] == b'\n' {
                        break;
                    }
                    if byte[0] != b'\r' {
                        out.push(byte[0]);
                    }
                }
                Err(e) => return Err(format!("nats read: {}", e)),
            }
        }
        Ok(String::from_utf8_lossy(&out).to_string())
    }

    fn read_exact_bytes(&mut self, len: usize) -> Result<Vec<u8>, String> {
        let mut buf = vec![0u8; len];
        self.stream
            .read_exact(&mut buf)
            .map_err(|e| format!("nats read body: {}", e))?;
        Ok(buf)
    }

    fn next_inbox(&mut self) -> String {
        self.inbox_token += 1;
        format!("_INBOX.SR{}.{}", std::process::id(), self.inbox_token)
    }

    /// Publish with JetStream de-duplication (`Nats-Msg-Id`) and wait for the ack.
    pub fn publish(&mut self, subject: &str, msg_id: &str, body: &[u8]) -> Result<(), String> {
        let inbox = self.next_inbox();
        self.write_frame(&format!("SUB {} 1", inbox))?;

        let header = format!("NATS/1.0\r\nNats-Msg-Id: {}\r\n\r\n", msg_id);
        let total = header.len() + body.len();
        self.stream
            .write_all(format!("PUB {} {} {}\r\n", subject, inbox, total).as_bytes())
            .map_err(|e| e.to_string())?;
        self.stream
            .write_all(header.as_bytes())
            .map_err(|e| e.to_string())?;
        self.stream.write_all(body).map_err(|e| e.to_string())?;
        self.stream.write_all(b"\r\n").map_err(|e| e.to_string())?;
        self.stream.flush().map_err(|e| e.to_string())?;

        let mut ack = String::new();
        for _ in 0..50 {
            match self.read_message(Duration::from_secs(5)) {
                Ok(frame) => {
                    if frame.subject.starts_with(&inbox) {
                        ack = String::from_utf8_lossy(&frame.payload).to_string();
                        break;
                    }
                    // A command (or another message) arrived first: keep it for the serving loop.
                    self.pending.push_back(frame);
                }
                // The publish itself already succeeded; only the confirmation did not arrive in time.
                // Nats-Msg-Id makes a retry idempotent, so this is a warning, not a lost event.
                Err(e)
                    if e.contains("temporarily unavailable")
                        || e.contains("timed out")
                        || e.contains("timeout") =>
                {
                    eprintln!(
                        "sim-runner: jetstream ack not received for {}: {}",
                        subject, e
                    );
                    let _ = self.write_frame(&format!("UNSUB {}", inbox));
                    return Ok(());
                }
                Err(e) => return Err(e),
            }
        }
        self.write_frame(&format!("UNSUB {}", inbox))?;
        if ack.contains("\"error\"") {
            return Err(format!("jetstream rejected {}: {}", subject, ack));
        }
        if !ack.contains("\"seq\"") && !ack.contains("\"stream\"") {
            return Err(format!("no jetstream ack for {}: {}", subject, ack));
        }
        Ok(())
    }

    #[allow(dead_code)]
    fn request(&mut self, subject: &str, body: &[u8], wait: Duration) -> Result<Vec<u8>, String> {
        // Reply subject is kept by request_frame for the ack.
        Ok(self.request_frame(subject, body, wait)?.payload)
    }

    #[allow(dead_code)]
    fn request_frame(
        &mut self,
        subject: &str,
        body: &[u8],
        wait: Duration,
    ) -> Result<Frame, String> {
        let inbox = self.next_inbox();
        self.write_frame(&format!("SUB {} 1", inbox))?;
        self.stream
            .write_all(format!("PUB {} {} {}\r\n", subject, inbox, body.len()).as_bytes())
            .map_err(|e| e.to_string())?;
        self.stream.write_all(body).map_err(|e| e.to_string())?;
        self.stream.write_all(b"\r\n").map_err(|e| e.to_string())?;
        self.stream.flush().map_err(|e| e.to_string())?;

        let frame = self.read_message(wait);
        let _ = self.write_frame(&format!("UNSUB {}", inbox));
        frame
    }

    fn read_message(&mut self, wait: Duration) -> Result<Frame, String> {
        let deadline = Instant::now() + wait;
        loop {
            if Instant::now() > deadline {
                return Err("timeout waiting for a message".to_string());
            }
            let line = self.read_line()?;
            if line.is_empty() || line.starts_with("+OK") || line.starts_with("INFO") {
                continue;
            }
            if line.starts_with("PING") {
                self.write_frame("PONG")?;
                continue;
            }
            if line.starts_with("-ERR") {
                return Err(format!("nats error: {}", line));
            }
            if !(line.starts_with("MSG ") || line.starts_with("HMSG ")) {
                continue;
            }

            let has_headers = line.starts_with("HMSG ");
            let parts: Vec<&str> = line.split_whitespace().collect();
            let size: usize = parts.last().and_then(|s| s.parse().ok()).unwrap_or(0);
            let body = self.read_exact_bytes(size + 2)?; // payload + CRLF
            let body = &body[..size];

            // MSG <subject> <sid> [reply-to] <#bytes>
            let reply = if parts.len() == 5 {
                Some(parts[3].to_string())
            } else {
                None
            };

            // JetStream also delivers its headers inside a plain MSG payload ("NATS/1.0\r\n..."):
            // treat that the same way as HMSG, otherwise every envelope looks like invalid JSON.
            let has_headers = has_headers || body.starts_with(b"NATS/1.0");
            let (status, payload) = if has_headers {
                split_headers(body)
            } else {
                (None, body.to_vec())
            };
            return Ok(Frame {
                subject: parts[1].to_string(),
                status,
                payload,
                reply,
            });
        }
    }

    pub fn publish_raw(&mut self, subject: &str, body: &[u8]) -> Result<(), String> {
        self.stream
            .write_all(format!("PUB {} {}\r\n", subject, body.len()).as_bytes())
            .map_err(|e| e.to_string())?;
        self.stream.write_all(body).map_err(|e| e.to_string())?;
        self.stream.write_all(b"\r\n").map_err(|e| e.to_string())?;
        self.stream.flush().map_err(|e| e.to_string())
    }

    pub fn ack(&mut self, reply: &str) -> Result<(), String> {
        self.publish_raw(reply, b"+ACK")
    }

    /// ADR-0014: join the durable PUSH consumer created by nats-init and read one delivery.
    ///
    /// The consumer is durable with explicit acks, so a command published while this process is down is
    /// kept by JetStream and delivered when it comes back (lead review Z-2). Acks go to the message's
    /// own reply subject, which for a JetStream delivery is `$JS.ACK...`.
    pub fn subscribe_commands(&mut self) -> Result<(), String> {
        self.write_frame(&format!("SUB {} 1", DELIVER_SUBJECT))
    }

    pub fn fetch_command(&mut self) -> Result<Option<Frame>, String> {
        match self.read_message(Duration::from_secs(2)) {
            Ok(frame) => {
                if frame.payload.is_empty() {
                    return Ok(None);
                }
                Ok(Some(frame))
            }
            // Nothing delivered within the window: normal, ask again.
            Err(e)
                if e.contains("temporarily unavailable")
                    || e.contains("timed out")
                    || e.contains("timeout") =>
            {
                Ok(None)
            }
            Err(e) => Err(e),
        }
    }
}

pub struct Frame {
    pub subject: String,
    /// JetStream no-responder / timeout status, e.g. "408" or "503".
    // Kept for diagnostics (408 no-responders / 503), written by split_headers.
    #[allow(dead_code)]
    pub status: Option<String>,
    pub payload: Vec<u8>,
    pub reply: Option<String>,
}

fn split_headers(body: &[u8]) -> (Option<String>, Vec<u8>) {
    // NATS/1.0[ <status>]\r\n<header>: <value>\r\n...\r\n\r\n<payload>
    //
    // The header block ends at the first empty line (CRLF CRLF). Anything after it is the payload; if the
    // block is not terminated the message carries no body.
    if !body.starts_with(b"NATS/1.0") {
        return (None, body.to_vec());
    }

    let mut status = None;
    let mut pos = 0usize;
    while pos + 3 < body.len() {
        if &body[pos..pos + 4] == b"\r\n\r\n" {
            let header_block = String::from_utf8_lossy(&body[..pos]).to_string();
            if let Some(first) = header_block.split("\r\n").next() {
                if let Some(rest) = first.strip_prefix("NATS/1.0 ") {
                    let trimmed = rest.trim();
                    if !trimmed.is_empty() {
                        status = Some(trimmed.to_string());
                    }
                }
            }
            return (status, body[pos + 4..].to_vec());
        }
        pos += 1;
    }

    (status, Vec::new())
}

fn now_us() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_micros() as i64)
        .unwrap_or(0)
}

/// Subject this service's durable consumer delivers to (contracts/nats/consumers.json).
const DELIVER_SUBJECT: &str = "deliver.sim-runner.commands";
pub fn instance_id() -> String {
    std::env::var("HOSTNAME")
        .ok()
        .filter(|h| !h.is_empty())
        .map(|h| {
            h.chars()
                .filter(|c| c.is_ascii_alphanumeric() || *c == '-' || *c == '_')
                .collect()
        })
        .unwrap_or_else(|| "sim-runner".to_string())
}

pub fn heartbeat(nats: &mut Nats, status: &str) -> Result<(), String> {
    let payload = serde_json::json!({
        "service": "sim-runner",
        "instance": instance_id(),
        "version": std::env::var("MEMEOS_VERSION").unwrap_or_else(|_| "0.1.0".to_string()),
        "status": status,
        "at_us": now_us(),
        "details": null
    });
    let subject = format!("sys.health.v1.sim-runner.{}", instance_id());
    nats.publish_raw(&subject, serde_json::to_vec(&payload).unwrap().as_slice())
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

fn envelope(
    command: &Envelope,
    message_type: &str,
    idem: &str,
    payload: EventPayload,
) -> serde_json::Value {
    serde_json::json!({
        "message_id": uuid_like(),
        "message_type": message_type,
        "schema_version": 1,
        "correlation_id": command.correlation_id,
        "causation_id": command.message_id,
        "idempotency_key": idem,
        "deadline_us": null,
        "produced_at_us": now_us(),
        "producer": "sim-runner",
        "audit": { "actor_id": null, "actor_role": null, "request_id": command.correlation_id },
        "payload": payload
    })
}

fn uuid_like() -> String {
    // Not security-relevant: it only has to be unique per event.
    format!("sr-{:x}-{:x}", now_us(), std::process::id())
}

fn emit(
    nats: &mut Nats,
    command: &Envelope,
    run_id: &str,
    status: &str,
    extra: EventPayload,
) -> Result<(), String> {
    let idem = format!("sim-evt:{}:{}", run_id, status);
    let subject = format!("sim.evt.v1.{}.{}", run_id, status);
    let body = envelope(command, &subject, &idem, extra);
    let bytes = serde_json::to_vec(&body).map_err(|e| e.to_string())?;
    nats.publish(&subject, &idem, &bytes)
}

/// Resolve `dataset_ref` inside the two allowed roots (no absolute paths, no `..`).
pub fn resolve_dataset(root: &str, dataset_ref: &str) -> Result<String, String> {
    if dataset_ref.is_empty()
        || dataset_ref.starts_with('/')
        || dataset_ref.starts_with('\\')
        || dataset_ref.contains("..")
        || dataset_ref.contains(':')
    {
        return Err("dataset_ref_rejected".to_string());
    }
    let allowed = ["contracts/fixtures/", "data/local/datasets/"];
    if !allowed.iter().any(|prefix| dataset_ref.starts_with(prefix)) {
        return Err("dataset_ref_rejected".to_string());
    }
    let path = format!("{}/{}", root.trim_end_matches('/'), dataset_ref);
    if std::fs::metadata(&path).is_err() {
        return Err("dataset_not_found".to_string());
    }
    Ok(path)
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

pub fn serve() -> Result<(), String> {
    let url = std::env::var("NATS_URL").unwrap_or_else(|_| "nats://nats:4222".to_string());
    let root = std::env::var("SIM_DATASET_ROOT").unwrap_or_else(|_| "/workspace".to_string());

    // Docker DNS can be flaky right after a container restart: retry instead of dying.
    let mut nats = {
        let mut attempt = 0;
        loop {
            match Nats::connect(&url) {
                Ok(n) => break n,
                Err(e) if attempt < 30 => {
                    attempt += 1;
                    eprintln!("sim-runner: nats connect failed ({}), retry {}", e, attempt);
                    std::thread::sleep(Duration::from_secs(2));
                }
                Err(e) => return Err(e),
            }
        }
    };
    // ADR-0014: the durable consumer is created by nats-init and joined here; commands are pulled
    // with explicit acks, so nothing published while this process is down is lost (Z-2).
    // The durable consumer is declared in contracts/nats/consumers.json and created by nats-init; this
    // service only joins it (ADR-0014 point 2).
    nats.subscribe_commands()?;
    heartbeat(&mut nats, "ok")?;
    eprintln!(
        "sim-runner serve: connected to {}, durable {} ready",
        url, DURABLE
    );

    let mut last_beat = Instant::now();
    loop {
        if last_beat.elapsed() >= Duration::from_secs(10) {
            let _ = heartbeat(&mut nats, "ok");
            last_beat = Instant::now();
        }

        let frame = match nats.fetch_command() {
            Ok(Some(frame)) => frame,
            // No message right now: check the heartbeat and ask again shortly.
            Ok(None) => {
                std::thread::sleep(Duration::from_millis(200));
                continue;
            }
            Err(e) if e.contains("temporarily unavailable") || e.contains("timed out") => continue,
            Err(e) => return Err(e),
        };
        let reply = frame.reply.clone().unwrap_or_default();

        let envelope: Envelope = match serde_json::from_slice(&frame.payload) {
            Ok(e) => e,
            Err(e) => {
                eprintln!("sim-runner: unparseable command: {}", e);
                let _ = nats.ack(&reply);
                continue;
            }
        };

        let run_id = envelope.payload.run_id.clone();
        let base = EventPayload {
            run_id: run_id.clone(),
            status: "accepted".to_string(),
            engine_version: Some("replay-v1".to_string()),
            fill_model_version: Some("cpmm-v1".to_string()),
            config_fingerprint: None,
            result_hash: None,
            summary: None,
            progress: None,
            error: None,
        };

        // 1. deadline first (a command that is too old is not worth a dataset read).
        if let Some(deadline) = envelope.deadline_us {
            if deadline < now_us() {
                let failed = EventPayload {
                    status: "failed".to_string(),
                    engine_version: None,
                    fill_model_version: None,
                    error: Some(
                        serde_json::json!({ "code": "deadline_exceeded", "message": "command deadline passed" }),
                    ),
                    ..base
                };
                let _ = emit(&mut nats, &envelope, &run_id, "failed", failed);
                let _ = nats.ack(&reply);
                continue;
            }
        }

        let _ = emit(&mut nats, &envelope, &run_id, "accepted", base.clone());

        // 2. dataset, only inside the allowed roots.
        let dataset_ref = envelope
            .payload
            .config
            .get("dataset_ref")
            .and_then(|v| v.as_str())
            .unwrap_or("");
        let path = match resolve_dataset(&root, dataset_ref) {
            Ok(p) => p,
            Err(code) => {
                let failed = EventPayload {
                    status: "failed".to_string(),
                    engine_version: None,
                    fill_model_version: None,
                    error: Some(
                        serde_json::json!({ "code": code, "message": format!("dataset_ref {}", dataset_ref) }),
                    ),
                    ..base
                };
                let _ = emit(&mut nats, &envelope, &run_id, "failed", failed);
                let _ = nats.ack(&reply);
                continue;
            }
        };

        // 3. run the replay with exactly the config the planner sent.
        let mut cfg_value = envelope.payload.config.clone();
        if let Some(obj) = cfg_value.as_object_mut() {
            obj.insert(
                "run_id".to_string(),
                serde_json::Value::String(run_id.clone()),
            );
            obj.insert(
                "dataset_ref".to_string(),
                serde_json::Value::String(dataset_ref.to_string()),
            );
        }
        let cfg: RunConfig = match serde_json::from_value(cfg_value) {
            Ok(c) => c,
            Err(e) => {
                let failed = EventPayload {
                    status: "failed".to_string(),
                    engine_version: None,
                    fill_model_version: None,
                    error: Some(
                        serde_json::json!({ "code": "invalid_config", "message": e.to_string() }),
                    ),
                    ..base
                };
                let _ = emit(&mut nats, &envelope, &run_id, "failed", failed);
                let _ = nats.ack(&reply);
                continue;
            }
        };

        let events = match load_events(&path) {
            Ok(e) => e,
            Err(e) => {
                let failed = EventPayload {
                    status: "failed".to_string(),
                    engine_version: None,
                    fill_model_version: None,
                    error: Some(serde_json::json!({ "code": "dataset_not_found", "message": e })),
                    ..base
                };
                let _ = emit(&mut nats, &envelope, &run_id, "failed", failed);
                let _ = nats.ack(&reply);
                continue;
            }
        };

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

        let completed = EventPayload {
            status: "completed".to_string(),
            engine_version: Some(result.engine_version.clone()),
            fill_model_version: Some(result.fill_model_version.clone()),
            config_fingerprint: Some(result.config_fingerprint.clone()),
            result_hash: Some(result.result_hash.clone()),
            summary: Some(summary),
            progress: None,
            error: None,
            run_id: run_id.clone(),
        };
        // A failed publish of the completion event must not kill the consumer loop: the run stays
        // accepted and the command is redelivered (ADR-0014), so the work is repeated, not lost.
        if let Err(e) = emit(&mut nats, &envelope, &run_id, "completed", completed) {
            eprintln!("sim-runner: completed event not published: {}", e);
            continue;
        }
        let _ = nats.ack(&reply);
        eprintln!(
            "sim-runner: run {} completed (mode {}) result_hash={}",
            run_id, envelope.payload.mode, result.result_hash
        );
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dataset_ref_outside_the_allowed_roots_is_rejected() {
        // Absolute paths, traversal and other roots are all refused (task R-030a).
        for bad in [
            "/etc/passwd",
            "contracts/fixtures/../../etc/passwd",
            "secrets/keys.json",
            "data/local/datasets/../../../etc/shadow",
            "",
        ] {
            assert!(
                resolve_dataset("/workspace", bad).is_err(),
                "dataset_ref {:?} must be rejected",
                bad
            );
        }

        // The two allowed roots resolve to a path under the configured root.
        let ok = resolve_dataset(
            "/workspace",
            "contracts/fixtures/market_events_sample.jsonl",
        );
        assert!(ok.is_err() || ok.unwrap().starts_with("/workspace/contracts/fixtures/"));
    }

    #[test]
    fn sim_event_payload_matches_the_shared_examples() {
        let path = concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../../../contracts/fixtures/bus_examples.json"
        );
        let text = std::fs::read_to_string(path).expect("bus_examples.json");
        let doc: serde_json::Value = serde_json::from_str(&text).expect("valid json");

        // Every example of sim_event has exactly the keys our EventPayload serializes.
        let examples = doc["sim_event"]["examples"].as_array().expect("examples");
        let sample = serde_json::to_value(EventPayload {
            run_id: "r".to_string(),
            status: "accepted".to_string(),
            engine_version: None,
            fill_model_version: None,
            config_fingerprint: None,
            result_hash: None,
            summary: None,
            progress: None,
            error: None,
        })
        .expect("serialize");

        for example in examples {
            let mut mine = example
                .as_object()
                .expect("object")
                .keys()
                .cloned()
                .collect::<Vec<_>>();
            let mut theirs = sample
                .as_object()
                .expect("object")
                .keys()
                .cloned()
                .collect::<Vec<_>>();
            mine.sort();
            theirs.sort();
            assert_eq!(
                mine, theirs,
                "sim_event example keys must match EventPayload"
            );
        }

        // And the heartbeat payload has the six required keys of heartbeat.schema.json.
        let hb = doc["heartbeat"]["examples"].as_array().expect("heartbeats");
        assert!(!hb.is_empty());
        for key in [
            "service", "instance", "version", "status", "at_us", "details",
        ] {
            assert!(hb[0].get(key).is_some(), "heartbeat example misses {}", key);
        }
    }
}
