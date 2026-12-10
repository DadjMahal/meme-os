//! sim-runner: thin shell around `sim-core`.
//!
//! Two modes:
//!   `sim-runner <events.jsonl> <run-config.json>`  file mode: prints RunResult JSON (Phase 0)
//!   `sim-runner serve`                             NATS mode (task R-030a): consume `sim.cmd.v1.start`
//!                                                  from JetStream, publish `sim.evt.v1.<run_id>.*`,
//!                                                  report a heartbeat every 10 s.
//!
//! All I/O lives here (never in sim-core); paper_orders/paper_fills persistence stays in R-030 (Phase 3).

mod command;
mod serve;
mod store;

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

    if args.len() == 2 && args[1] == "serve" {
        return match serve::run() {
            Ok(()) => ExitCode::SUCCESS,
            Err(e) => {
                eprintln!("sim-runner serve failed: {}", e);
                ExitCode::FAILURE
            }
        };
    }

    if args.len() != 3 {
        eprintln!("usage: sim-runner <events.jsonl> <run-config.json>");
        eprintln!("       sim-runner serve");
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
