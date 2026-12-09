//! The command line of the local ingestor (R-010).

use ingestor::{synthetic, Source};

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();

    match args.first().map(String::as_str) {
        // R-010 acceptance: the Rust source must print exactly the fixture bytes.
        Some("--emit-jsonl") => {
            let events = synthetic::events();
            print!("{}", synthetic::to_jsonl(&events));
        }
        _ => {
            eprintln!(
                "ingestor: usage:
  ingestor --emit-jsonl   # R-010: synthetic dataset as canonical JSONL"
            );
            let mut source = synthetic::SyntheticSource::new();
            let _ = source.name();
            std::process::exit(2);
        }
    }
}
