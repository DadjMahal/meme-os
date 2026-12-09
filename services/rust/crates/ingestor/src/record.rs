//! R-042 — the record source: the canonical JSONL played back through the same `Source` trait.
//!
//! A recorded file is not "another data format": it is the exact bytes the pipeline is expected to carry.
//! The source therefore keeps the line it read next to the parsed event, so publishing can write back the
//! original line instead of a re-serialized copy. That is what makes "the stream equals the file byte for
//! byte" a testable statement rather than a hope.

use std::io::BufRead;
use std::path::{Path, PathBuf};

use meme_contracts::MarketEvent;

/// One recorded event: the parsed value and the line it came from.
#[derive(Debug, Clone)]
pub struct RecordedEvent {
    pub event: MarketEvent,
    /// The original JSON line without the trailing newline.
    pub raw: String,
}

impl RecordedEvent {
    /// What goes on the bus: the recorded bytes.
    pub fn body(&self) -> Vec<u8> {
        self.raw.as_bytes().to_vec()
    }
}

/// Reads a canonical JSONL file (one `MarketEvent` per line).
#[derive(Debug, Clone)]
pub struct RecordSource {
    path: PathBuf,
    events: Vec<RecordedEvent>,
    next: usize,
}

impl RecordSource {
    pub fn open(path: impl AsRef<Path>) -> Result<Self, String> {
        let path = path.as_ref().to_path_buf();
        let file = std::fs::File::open(&path).map_err(|e| format!("{}: {}", path.display(), e))?;
        let mut events = Vec::new();

        for (index, line) in std::io::BufReader::new(file).lines().enumerate() {
            let line = line.map_err(|e| format!("{}: {}", path.display(), e))?;
            if line.trim().is_empty() {
                continue;
            }
            let event: MarketEvent = serde_json::from_str(&line)
                .map_err(|e| format!("{} line {}: {}", path.display(), index + 1, e))?;
            events.push(RecordedEvent { event, raw: line });
        }

        Ok(Self {
            path,
            events,
            next: 0,
        })
    }

    pub fn path(&self) -> &Path {
        &self.path
    }

    pub fn len(&self) -> usize {
        self.events.len()
    }

    pub fn is_empty(&self) -> bool {
        self.events.is_empty()
    }

    /// The whole file, in order — used by the CLI and by the acceptance comparison.
    pub fn all(&self) -> &[RecordedEvent] {
        &self.events
    }

    /// Re-serializing the parsed event must give the recorded line back, byte for byte.
    /// A failure means the Rust contract and the file have drifted apart.
    pub fn round_trip_mismatches(&self) -> Vec<(usize, String)> {
        let mut mismatches = Vec::new();

        for (index, recorded) in self.events.iter().enumerate() {
            let rendered = serde_json::to_string(&recorded.event).unwrap_or_default();
            if rendered != recorded.raw {
                mismatches.push((index, recorded.raw.clone()));
            }
        }

        mismatches
    }
}

impl crate::Source for RecordSource {
    fn name(&self) -> &str {
        "record"
    }

    fn poll(&mut self, sink: &mut dyn FnMut(MarketEvent)) -> Result<(), String> {
        if let Some(recorded) = self.events.get(self.next) {
            self.next += 1;
            sink(recorded.event.clone());
        }

        Ok(())
    }

    fn finished(&self) -> bool {
        self.next >= self.events.len()
    }
}
