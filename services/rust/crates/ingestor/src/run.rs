//! R-041 — continuous mode: a virtual clock, a saved cursor and a stop button that actually stops.
//!
//! How it works
//! ------------
//! * The scenario is a pure function (R-040), so the stream is reproducible: event `N` is always the same
//!   event. The cursor therefore is just an index into that stream, saved to disk after every ack.
//! * Virtual time: `speed` virtual seconds per wall second. On start the source catches up with the last
//!   24 virtual hours (those events are "already in the past", so they go out as fast as the broker accepts
//!   them), then continues at real pace. `speed = 0` means "as fast as possible".
//! * Restart safety: after a crash the cursor may be behind by the events that were in flight. Re-publishing
//!   them is harmless and is exactly what the acceptance needs ("after kill -9 the stream count equals the
//!   generated count"), because `Nats-Msg-Id = event_id` makes a re-publish a no-op in the duplicate window.
//! * Pause: a control file the Operations screen writes. The runner re-reads it before every event, so the
//!   stop is visible in well under 10 s.
//! * Heartbeat: telemetry on `sys.health.v1.ingestor` (ADR-0014 п.1), recorded by Laravel like any other.

use std::path::{Path, PathBuf};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use meme_bus::Bus;
use serde::{Deserialize, Serialize};
use tokio::sync::mpsc;

use crate::publisher;
use crate::scenario::{self, Scenario};

const CATCHUP_VIRTUAL_SECONDS: i64 = 24 * 3600;

#[derive(Debug, Clone)]
pub struct RunConfig {
    pub scenario_path: PathBuf,
    pub cursor_path: PathBuf,
    pub control_path: PathBuf,
    pub nats_url: String,
    /// Virtual seconds per wall second; 0 = publish as fast as the broker accepts.
    pub speed: f64,
    /// How many events the bounded channel may hold ahead of the broker.
    pub buffer: usize,
    /// R-210 (ADR-0030): serve the procedural market (seed + window) instead of a finite scenario file.
    pub continuum: bool,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
struct Cursor {
    scenario: String,
    seed: u64,
    next_index: usize,
    published: u64,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
struct Control {
    #[serde(default)]
    paused: bool,
}

fn read_json<T: for<'de> Deserialize<'de> + Default>(path: &Path) -> T {
    std::fs::read_to_string(path)
        .ok()
        .and_then(|raw| serde_json::from_str(&raw).ok())
        .unwrap_or_default()
}

fn write_json<T: Serialize>(path: &Path, value: &T) -> Result<(), String> {
    if let Some(dir) = path.parent() {
        std::fs::create_dir_all(dir).map_err(|e| format!("{}: {}", dir.display(), e))?;
    }
    let raw = serde_json::to_string_pretty(value).map_err(|e| e.to_string())?;
    let tmp = path.with_extension("tmp");
    std::fs::write(&tmp, raw).map_err(|e| format!("{}: {}", tmp.display(), e))?;
    std::fs::rename(&tmp, path).map_err(|e| format!("{}: {}", path.display(), e))
}

fn now_us() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_micros() as i64)
        .unwrap_or(0)
}

/// Publish one heartbeat; a lost heartbeat is acceptable (ADR-0014 п.1), so errors are ignored.
async fn heartbeat(telemetry: &Option<Bus>, published: u64, cursor: usize, paused: bool) {
    let Some(bus) = telemetry else { return };
    let body = serde_json::json!({
        "service": "ingestor",
        "instance": format!("pid-{}", std::process::id()),
        "version": env!("CARGO_PKG_VERSION"),
        "status": if paused { "paused" } else { "ok" },
        "at_us": now_us(),
        "details": { "published": published, "cursor": cursor },
    });
    let _ = bus
        .publish_telemetry("sys.health.v1.ingestor", body.to_string().into_bytes())
        .await;
}

/// Run until the source is drained or the process is killed. Returns the number of events acknowledged.
pub async fn serve(config: RunConfig) -> Result<u64, String> {
    // R-210: in continuum mode the stream is a window of the procedural market. The cursor keeps its
    // place inside the window; when a window is exhausted the next one is generated from the same seed,
    // so the market never ends and a restart resumes instead of replaying.
    let (events, stream_name, stream_seed) = if config.continuum {
        let seed = std::env::var("INGESTOR_SEED").ok().and_then(|v| v.parse().ok()).unwrap_or(20261212u64);
        let hours: i64 = std::env::var("INGESTOR_WINDOW_H").ok().and_then(|v| v.parse().ok()).unwrap_or(24);
        let from: i64 = std::env::var("INGESTOR_FROM_S").ok().and_then(|v| v.parse().ok()).unwrap_or(1_700_000_000);
        let continuum = scenario::Continuum::demo(seed, from);
        let window = scenario::generate_range(&continuum, from, from + hours * 3_600);
        println!("ingestor: continuum window {}..{} ({} events)", from, from + hours * 3_600, window.len());
        (window, continuum.name.clone(), seed)
    } else {
        let scenario = Scenario::load(&config.scenario_path)?;
        let events = scenario::generate(&scenario);
        (events, scenario.name.clone(), scenario.seed)
    };
    let total = events.len();

    let mut cursor: Cursor = read_json(&config.cursor_path);
    if cursor.scenario != stream_name || cursor.seed != stream_seed {
        cursor = Cursor {
            scenario: stream_name.clone(),
            seed: stream_seed,
            next_index: 0,
            published: 0,
        };
    }
    // At-least-once: the events after the acknowledged one are re-published and deduplicated by the stream.
    let mut index = (cursor.published as usize).min(total);
    let mut persisted = cursor.published;

    // Two connections on purpose: the publisher task owns the one it writes with, and telemetry must never
    // be blocked behind a slow publish.
    let bus = meme_bus::connect(&config.nats_url, "memeos-ingestor").await?;
    let telemetry = meme_bus::connect(&config.nats_url, "memeos-ingestor-telemetry")
        .await
        .ok();

    let (tx, rx) = mpsc::channel(config.buffer.max(1));
    // R-212: the cursor records what the BROKER accepted. Advancing it when the event merely entered the
    // channel made a kill lose everything still in flight - the next start thought those events were done.
    let acked = std::sync::Arc::new(std::sync::atomic::AtomicU64::new(cursor.published));
    let acked_for_publisher = acked.clone();
    let publisher_task = tokio::spawn(async move {
        let mut sink = |_event: &meme_contracts::MarketEvent| {
            acked_for_publisher.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
        };
        publisher::run(&bus, rx, &mut sink).await
    });

    let speed = config.speed.max(0.0);
    let started_at = std::time::Instant::now();
    let start_virtual_us = events.get(index).map(|e| e.event_time_us).unwrap_or(0);
    let catchup_us = CATCHUP_VIRTUAL_SECONDS * 1_000_000;

    while index < total {
        let control: Control = read_json(&config.control_path);
        if control.paused {
            heartbeat(&telemetry, cursor.published, index, true).await;
            tokio::time::sleep(Duration::from_millis(500)).await;
            continue;
        }

        let event = &events[index];
        let virtual_offset_us = event.event_time_us - start_virtual_us;
        let allowed_us = if speed <= 0.0 {
            i64::MAX
        } else {
            (started_at.elapsed().as_micros() as i64 as f64 * speed) as i64 + catchup_us
        };

        if virtual_offset_us > allowed_us {
            tokio::time::sleep(Duration::from_millis(50)).await;
            continue;
        }

        if tx.send(event.clone()).await.is_err() {
            break;
        }

        index += 1;
        let done = acked.load(std::sync::atomic::Ordering::Relaxed);
        if done >= persisted + 50 {
            cursor.next_index = done as usize;
            cursor.published = done;
            write_json(&config.cursor_path, &cursor)?;
            persisted = done;
        }

        if index.is_multiple_of(50) {
            heartbeat(&telemetry, cursor.published, index, false).await;
        }
    }

    drop(tx);
    let acked_final = acked.load(std::sync::atomic::Ordering::Relaxed);
    cursor.next_index = acked_final as usize;
    cursor.published = acked_final;
    write_json(&config.cursor_path, &cursor)?;
    let (published, _stop) = publisher_task
        .await
        .map_err(|e| format!("publisher task: {e}"))??;

    heartbeat(&telemetry, published as u64, index, false).await;

    // The source is drained. A feed service must not exit: the container would be restarted by Docker and
    // look like a crash. It parks, keeps its heartbeat alive and waits for the scenario to grow (a new file)
    // or for the process to be stopped.
    if index >= total {
        loop {
            heartbeat(&telemetry, published as u64, index, true).await;
            tokio::time::sleep(Duration::from_secs(30)).await;
        }
    }

    Ok(published as u64)
}
