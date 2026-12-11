//! R-042 acceptance: the record source carries the canonical file byte for byte.

use std::path::PathBuf;

use ingestor::record::RecordSource;
use ingestor::Source;

fn fixture() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../../contracts/fixtures/market_events_sample.jsonl")
        .canonicalize()
        .expect("the canonical sample dataset exists")
}

#[test]
fn parsing_and_re_serializing_gives_the_recorded_line_back() {
    let source = RecordSource::open(fixture()).expect("the record opens");
    let mismatches = source.round_trip_mismatches();

    assert!(
        mismatches.is_empty(),
        "{} line(s) do not survive the round trip, first: {:?}",
        mismatches.len(),
        mismatches
            .first()
            .map(|(i, line)| (i, &line[..line.len().min(120)]))
    );
    assert_eq!(source.len(), 124, "the sample dataset has 124 events");
}

#[test]
fn the_published_body_is_the_recorded_body() {
    let source = RecordSource::open(fixture()).expect("the record opens");
    let file = std::fs::read_to_string(fixture()).expect("fixture is readable");

    // What the publisher writes for each event must concatenate back to the file.
    let mut replayed = String::new();
    for recorded in source.all() {
        replayed.push_str(&String::from_utf8(recorded.body()).expect("utf-8"));
        replayed.push('\n');
    }

    assert_eq!(
        file, replayed,
        "the produced stream must equal market_events_sample.jsonl"
    );
}

#[test]
fn the_source_hands_events_out_in_file_order_and_then_stops() {
    let mut source = RecordSource::open(fixture()).expect("the record opens");
    let expected: Vec<String> = source
        .all()
        .iter()
        .map(|r| r.event.event_id.clone())
        .collect();

    let mut seen = Vec::new();
    while !source.finished() {
        source
            .poll(&mut |event| seen.push(event.event_id))
            .expect("poll never fails for a file source");
    }

    assert_eq!(seen, expected, "the record is played in file order");
    assert!(source.finished(), "a finite source reports that it is done");
}
