//! The command line of the local ingestor (R-010, R-041).

use std::path::PathBuf;

use ingestor::{run, scenario, synthetic};

fn env_or(key: &str, default: &str) -> String {
    std::env::var(key).unwrap_or_else(|_| default.to_string())
}

#[tokio::main]
async fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();

    match args.first().map(String::as_str) {
        // R-010 acceptance: the Rust source prints exactly the fixture bytes.
        Some("--emit-jsonl") => {
            print!("{}", synthetic::to_jsonl(&synthetic::events()));
        }
        // R-041: continuous mode against a live NATS.
        Some("serve") => {
            let config = run::RunConfig {
                scenario_path: PathBuf::from(env_or(
                    "INGESTOR_SCENARIO",
                    "../../contracts/synth/v1/synth_scenario_demo.json",
                )),
                cursor_path: PathBuf::from(env_or("INGESTOR_CURSOR", "/data/ingestor/cursor.json")),
                control_path: PathBuf::from(env_or(
                    "INGESTOR_CONTROL",
                    "/data/ingestor/control.json",
                )),
                nats_url: env_or("NATS_URL", "nats://nats:4222"),
                speed: env_or("INGESTOR_SPEED", "60").parse().unwrap_or(60.0),
                buffer: env_or("INGESTOR_BUFFER", "64").parse().unwrap_or(64),
                continuum: env_or("INGESTOR_CONTINUUM", "false") == "true",
            };

            match run::serve(config).await {
                Ok(published) => println!("ingestor: {published} event(s) acknowledged"),
                Err(e) => {
                    eprintln!("ingestor: {e}");
                    std::process::exit(1);
                }
            }
        }
        // R-042: play the canonical record and print the bodies that go on the bus.
        Some("--record-jsonl") => {
            let path = args.get(1).cloned().unwrap_or_else(|| {
                "../../contracts/fixtures/market_events_sample.jsonl".to_string()
            });
            match ingestor::record::RecordSource::open(&path) {
                Ok(source) => {
                    for recorded in source.all() {
                        println!("{}", String::from_utf8_lossy(&recorded.body()));
                    }
                }
                Err(e) => {
                    eprintln!("ingestor: {e}");
                    std::process::exit(1);
                }
            }
        }
        // R-040 debug helper: print a scenario as JSONL, so a scenario is inspectable without NATS.
        Some("--scenario-jsonl") => {
            let path = args
                .get(1)
                .cloned()
                .unwrap_or_else(|| "../../contracts/synth/v1/synth_scenario_demo.json".to_string());
            match scenario::Scenario::load(std::path::Path::new(&path)) {
                Ok(s) => print!("{}", synthetic::to_jsonl(&scenario::generate(&s))),
                Err(e) => {
                    eprintln!("ingestor: {e}");
                    std::process::exit(1);
                }
            }
        }
        _ => {
            eprintln!(
                "ingestor: usage:\n  ingestor --emit-jsonl                 # R-010 canonical dataset\n  ingestor --scenario-jsonl [file]      # R-040 scenario as JSONL\n  ingestor serve                        # R-041 continuous mode"
            );
            std::process::exit(2);
        }
    }
}
