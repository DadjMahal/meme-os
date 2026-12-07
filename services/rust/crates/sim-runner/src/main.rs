//! sim-runner: thin shell around `sim-core`.
//!
//! Phase 0: file mode only  ->  `sim-runner <events.jsonl> <run-config.json>` prints RunResult JSON.
//! Phase 3 (task R-030): NATS mode - consume `sim.cmd.v1.start`, load dataset, publish
//! `sim.evt.v1.<run_id>.*`, write paper_orders/paper_fills. All I/O lives here, never in sim-core.

use std::io::BufRead;
use std::process::ExitCode;

use meme_contracts::MarketEvent;
use sim_core::replay::{build_strategy, run_replay, RunConfig};

fn run(events_path: &str, cfg_path: &str) -> Result<(), Box<dyn std::error::Error>> {
    let cfg: RunConfig = serde_json::from_str(&std::fs::read_to_string(cfg_path)?)?;
    let mut events: Vec<MarketEvent> = Vec::new();
    let reader = std::io::BufReader::new(std::fs::File::open(events_path)?);
    for (n, line) in reader.lines().enumerate() {
        let line = line?;
        if line.trim().is_empty() {
            continue;
        }
        let ev: MarketEvent =
            serde_json::from_str(&line).map_err(|e| format!("{}:{}: {}", events_path, n + 1, e))?;
        events.push(ev);
    }
    let mut strategy = build_strategy(&cfg.strategy);
    let result = run_replay(&events, strategy.as_mut(), &cfg);
    println!("{}", serde_json::to_string_pretty(&result)?);
    Ok(())
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().collect();
    if args.len() != 3 {
        eprintln!("usage: sim-runner <events.jsonl> <run-config.json>");
        return ExitCode::from(2);
    }
    match run(&args[1], &args[2]) {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("error: {}", e);
            ExitCode::FAILURE
        }
    }
}
