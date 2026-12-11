//! store-writer — the only writer of `market_events` (ADR-0019, task D-010).
//!
//! It joins the durable pull consumer `store-writer` on `MARKET_EVENTS`, keeps a batch in memory and inserts it
//! with `ON CONFLICT DO NOTHING`. Two consequences matter:
//!
//!   * replaying the same stream does not grow the table — the row key is `event_id` (with the event time, which
//!     is part of the table's primary key from Sprint 01);
//!   * a crash costs at most the batch in flight, because the broker only considers a message delivered after
//!     the insert committed: the ack follows the batch, never precedes it.
//!
//! The writer adapts to the table that already exists (it was created in Sprint 01): the columns it fills are
//! `event_id`, `source_id`, `source_event_id`, `revision`, `supersedes_event_id`, `event_type`, `finality`,
//! `chain_id`, `slot`, `event_time`, `observed_at`, `asset_ref`, `pool_ref`, `wallet_ref`, `side`, `quantity`,
//! `quote_amount`, `reserve_base`, `reserve_quote`, `pool_fee_bps`, `quality_flags`, `payload_ref`.

use std::time::{Duration, Instant};

use meme_bus::StreamExt;
use meme_contracts::{MarketEvent, QualityFlag};
use tokio_postgres::{Client, NoTls};

const BATCH_MAX: usize = 200;
const BATCH_WAIT_MS: u64 = 250;

fn quality_json(event: &MarketEvent) -> String {
    let flags: Vec<&str> = event
        .quality_flags
        .iter()
        .map(|flag| match flag {
            QualityFlag::Delayed => "delayed",
            QualityFlag::Incomplete => "incomplete",
            QualityFlag::Unconfirmed => "unconfirmed",
            QualityFlag::Corrected => "corrected",
            QualityFlag::StaleQuote => "stale_quote",
            QualityFlag::ProviderGap => "provider_gap",
        })
        .collect();

    serde_json::json!(flags).to_string()
}

fn event_type(event: &MarketEvent) -> String {
    serde_json::to_value(event.event_type)
        .ok()
        .and_then(|v| v.as_str().map(str::to_string))
        .unwrap_or_else(|| "unknown".to_string())
}

fn finality(event: &MarketEvent) -> String {
    serde_json::to_value(event.finality)
        .ok()
        .and_then(|v| v.as_str().map(str::to_string))
        .unwrap_or_else(|| "provisional".to_string())
}

fn side(event: &MarketEvent) -> Option<String> {
    serde_json::to_value(event.side?)
        .ok()
        .and_then(|v| v.as_str().map(str::to_string))
}

/// Insert one batch as a single JSON parameter and let PostgreSQL unpack it.
///
/// One parameter instead of twenty-two is not just shorter: the batch arrives as one round trip, and the row
/// shape is described once, in SQL, right next to the table it writes.
pub async fn insert_batch(client: &Client, events: &[MarketEvent]) -> Result<usize, String> {
    if events.is_empty() {
        return Ok(0);
    }

    const SQL: &str = "INSERT INTO market_events (
            event_id, source_id, source_event_id, revision, supersedes_event_id, event_type, finality, chain_id,
            slot, event_time, observed_at, processed_at, asset_ref, pool_ref, wallet_ref, side, quantity, quote_amount,
            reserve_base, reserve_quote, pool_fee_bps, quality_flags, payload_ref
        )
        SELECT
            e->>'event_id', e->>'source_id', e->>'source_event_id', (e->>'revision')::int,
            nullif(e->>'supersedes_event_id',''), e->>'event_type', e->>'finality', e->>'chain_id',
            nullif(e->>'slot','')::bigint,
            to_timestamp((e->>'event_time_us')::bigint / 1000000.0),
            to_timestamp((e->>'observed_at_us')::bigint / 1000000.0),
            to_timestamp((e->>'processed_at_us')::bigint / 1000000.0),
            nullif(e->>'asset_ref',''), nullif(e->>'pool_ref',''), nullif(e->>'wallet_ref',''),
            nullif(e->>'side',''), nullif(e->>'quantity','')::numeric, nullif(e->>'quote_amount','')::numeric,
            nullif(e->>'reserve_base','')::numeric, nullif(e->>'reserve_quote','')::numeric,
            nullif(e->>'pool_fee_bps','')::int, coalesce(e->'quality_flags','[]'::jsonb),
            nullif(e->>'payload_ref','')
        FROM jsonb_array_elements(($1::text)::jsonb) AS e
        ON CONFLICT DO NOTHING";

    let payload: Vec<serde_json::Value> = events
        .iter()
        .map(|event| {
            let snapshot = event.liquidity_snapshot.as_ref();
            serde_json::json!({
                "event_id": event.event_id,
                "source_id": event.source_id,
                "source_event_id": event.source_event_id,
                "revision": event.revision,
                "supersedes_event_id": event.supersedes_event_id,
                "event_type": event_type(event),
                "finality": finality(event),
                "chain_id": event.chain_id,
                "slot": event.chain_position.slot.map(|s| s.to_string()),
                "event_time_us": event.event_time_us.to_string(),
                "observed_at_us": event.observed_at_us.to_string(),
                "processed_at_us": event.processed_at_us.to_string(),
                "asset_ref": event.asset_id,
                "pool_ref": event.pool_id,
                "wallet_ref": event.wallet_id,
                "side": side(event),
                "quantity": event.quantity.map(|v| v.to_string()),
                "quote_amount": event.quote_amount.map(|v| v.to_string()),
                "reserve_base": snapshot.map(|s| s.reserve_base.to_string()),
                "reserve_quote": snapshot.map(|s| s.reserve_quote.to_string()),
                "pool_fee_bps": snapshot.map(|s| s.fee_bps.to_string()),
                "quality_flags": serde_json::from_str::<serde_json::Value>(&quality_json(event))
                    .unwrap_or_else(|_| serde_json::json!([])),
                "payload_ref": event.payload_ref,
            })
        })
        .collect();

    let raw = serde_json::to_string(&payload).map_err(|e| format!("serialize batch: {e}"))?;

    client
        .execute(SQL, &[&raw])
        .await
        .map(|rows| rows as usize)
        .map_err(|e| format!("insert batch of {}: {e:?}", events.len()))
}

async fn connect(database_url: &str) -> Result<Client, String> {
    let (client, connection) = tokio_postgres::connect(database_url, NoTls)
        .await
        .map_err(|e| format!("postgres connect: {e}"))?;

    tokio::spawn(async move {
        if let Err(e) = connection.await {
            eprintln!("store-writer: postgres connection ended: {e}");
        }
    });

    Ok(client)
}

#[tokio::main]
async fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let nats_url = std::env::var("NATS_URL").unwrap_or_else(|_| "nats://nats:4222".to_string());
    let database_url = std::env::var("DATABASE_URL").unwrap_or_else(|_| {
        "host=postgres port=5432 dbname=memeos user=memeos password=memeos_dev_only".to_string()
    });

    if args.first().map(String::as_str) != Some("serve") {
        eprintln!("store-writer: usage: store-writer serve");
        std::process::exit(2);
    }

    let client = match connect(&database_url).await {
        Ok(client) => client,
        Err(e) => {
            eprintln!("store-writer: {e}");
            std::process::exit(1);
        }
    };

    let bus = match meme_bus::connect(&nats_url, "memeos-store-writer").await {
        Ok(bus) => bus,
        Err(e) => {
            eprintln!("store-writer: {e}");
            std::process::exit(1);
        }
    };

    let deliveries = match bus.deliveries("MARKET_EVENTS", "store-writer").await {
        Ok(d) => d,
        Err(e) => {
            eprintln!("store-writer: {e} (did `make nats-init` run?)");
            std::process::exit(1);
        }
    };

    let mut deliveries = deliveries;

    println!("store-writer: attached to MARKET_EVENTS/store-writer");

    let mut batch: Vec<MarketEvent> = Vec::with_capacity(BATCH_MAX);
    let mut pending: Vec<meme_bus::Delivery> = Vec::with_capacity(BATCH_MAX);
    let mut last_flush = Instant::now();
    let mut total_rows = 0usize;
    let started = Instant::now();

    loop {
        let deadline = tokio::time::sleep(Duration::from_millis(BATCH_WAIT_MS));
        tokio::pin!(deadline);

        let next = tokio::select! {
            message = deliveries.next() => message,
            _ = &mut deadline => None,
        };

        match next {
            Some(Ok(message)) => {
                match serde_json::from_slice::<MarketEvent>(&message.payload) {
                    Ok(event) => {
                        batch.push(event);
                        pending.push(message);
                    }
                    Err(e) => {
                        // A payload that is not a MarketEvent can never be stored: dead-letter it and move on.
                        eprintln!(
                            "store-writer: skipping a payload that is not a MarketEvent: {e}"
                        );
                        let _ = message.ack().await;
                    }
                }
            }
            Some(Err(e)) => {
                eprintln!("store-writer: delivery error: {e}");
                tokio::time::sleep(Duration::from_secs(1)).await;
            }
            None => {}
        }

        let full = batch.len() >= BATCH_MAX;
        let idle = !batch.is_empty() && last_flush.elapsed() > Duration::from_millis(BATCH_WAIT_MS);

        if full || idle {
            match insert_batch(&client, &batch).await {
                Ok(rows) => total_rows += rows,
                Err(e) => {
                    // No ack: the broker redelivers and the insert is idempotent, so a retry is safe.
                    eprintln!("store-writer: batch failed, not acking: {e}");
                    tokio::time::sleep(Duration::from_secs(1)).await;
                    continue;
                }
            }

            for message in pending.drain(..) {
                let _ = message.ack().await;
            }

            let elapsed = started.elapsed().as_secs_f64().max(0.001);
            println!(
                "store-writer: {} event(s) stored, {:.0} events/s",
                total_rows,
                total_rows as f64 / elapsed
            );

            batch.clear();
            last_flush = Instant::now();
        }
    }
}
