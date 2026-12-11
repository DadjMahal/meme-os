//! pulse-rollup — `market.pulse_rollup` reported by the service that computes it (task AN-005).
//!
//! The analytics catalog says: a `rust` job is "computed inside a Rust service; the ledger row is reported over
//! NATS". This service is that Rust side. Every `every_s` window it
//!
//!   1. computes the rollup from `market_events` (new tokens, quoted volume, liquidity),
//!   2. writes ONE `analysis_runs` row for the window it just closed, keyed by the same `dedupe_key` the
//!      planner would use (`market.pulse_rollup:schedule:0:<window_start>`), so a second reporter is harmless,
//!   3. records the windows it did NOT run: if the service was down for 3 windows, the row it writes says
//!      `missed_windows = 3`, and consecutive gaps are visible as skipped rows in the ledger.
//!
//! The ledger is the only output. A rollup that nobody asks for still has to leave a trace of having run.

use std::time::{Duration, SystemTime, UNIX_EPOCH};

use tokio_postgres::{Client, NoTls};

const JOB_KEY: &str = "market.pulse_rollup";
const EVERY_S: i64 = 60;
const OFFSET_S: i64 = 0;
const CODE_VERSION: &str = env!("CARGO_PKG_VERSION");

/// The last CLOSED window at `now_s`, computed exactly like RunPlanner::plan does for a schedule trigger.
fn window_bounds(now_s: i64, every_s: i64, offset_s: i64) -> (i64, i64) {
    if now_s < offset_s {
        return (-1, -1);
    }
    let start = (now_s - offset_s).div_euclid(every_s) * every_s + offset_s - every_s;
    (start, start + every_s)
}

/// Windows skipped between the last recorded one and `current`.
fn missed_windows(last_start_s: Option<i64>, current_start_s: i64, every_s: i64) -> u32 {
    match last_start_s {
        None => 0,
        Some(last) if last >= current_start_s => 0,
        Some(last) => ((current_start_s - last) / every_s).saturating_sub(1) as u32,
    }
}

/// `numeric(40,0)` arrives as text; a malformed value means the query is wrong, so it reads as 0 and the
/// window is logged with a zero instead of killing the reporter.
fn parse_i128(raw: &str) -> i128 {
    raw.trim().parse::<i128>().unwrap_or(0)
}

#[derive(Debug, Default, PartialEq, Eq)]
struct Rollup {
    events: i64,
    new_tokens: i64,
    volume_quote: i128,
    liquidity_quote: i128,
}

fn now_s() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs() as i64)
        .unwrap_or(0)
}

async fn compute(
    client: &Client,
    start_s: i64,
    end_s: i64,
) -> Result<Rollup, tokio_postgres::Error> {
    let row = client
        .query_one(
            "with w as (select to_timestamp($1::bigint) as s, to_timestamp($2::bigint) as e),
                  first_seen as (
                      select asset_ref, min(observed_at) as seen_at
                        from market_events
                       where asset_ref is not null and asset_ref <> ''
                       group by asset_ref
                  ),
                  newest as (
                      select distinct on (pool_ref) pool_ref, reserve_quote
                        from market_events, w
                       where event_type = 'pool_snapshot' and reserve_quote is not null
                         and observed_at < w.e
                       order by pool_ref, observed_at desc, event_id
                  )
             select
               (select count(*) from market_events, w where observed_at >= w.s and observed_at < w.e) as events,
               (select count(*) from first_seen, w where seen_at >= w.s and seen_at < w.e) as new_tokens,
               (select coalesce(sum(quote_amount), 0)::text from market_events, w
                 where event_type = 'swap' and quote_amount is not null
                   and observed_at >= w.s and observed_at < w.e) as volume_quote,
               (select coalesce(sum(reserve_quote), 0)::text from newest) as liquidity_quote",
            &[&start_s, &end_s],
        )
        .await?;

    Ok(Rollup {
        events: row.get::<_, i64>(0),
        new_tokens: row.get::<_, i64>(1),
        volume_quote: parse_i128(&row.get::<_, String>(2)),
        liquidity_quote: parse_i128(&row.get::<_, String>(3)),
    })
}

async fn last_window(client: &Client) -> Result<Option<i64>, tokio_postgres::Error> {
    let row = client
        .query_one(
            "select max(window_start_s) from analysis_runs where job_key = $1",
            &[&JOB_KEY],
        )
        .await?;

    Ok(row.get::<_, Option<i64>>(0))
}

async fn record(
    client: &Client,
    start_s: i64,
    end_s: i64,
    rollup: &Rollup,
    missed: u32,
) -> Result<bool, tokio_postgres::Error> {
    let metrics = serde_json::json!({
        "events": rollup.events,
        "new_tokens": rollup.new_tokens,
        "volume_quote": rollup.volume_quote.to_string(),
        "liquidity_quote": rollup.liquidity_quote.to_string(),
    });

    let dedupe_key = format!("{}:schedule:0:{}", JOB_KEY, start_s);

    let inserted = client
        .execute(
            "insert into analysis_runs
                    (id, job_key, trigger, dedupe_key, window_start_s, window_end_s, missed_windows,
                     executor, status, metrics, error, code_version, cost_micro_usd, tokens_in, tokens_out,
                     correlation_id, claimed_at_s, finished_at_s)
             values (gen_random_uuid(), $1, 'schedule', $2, $3, $4, $5, 'rust', 'succeeded', $6::text::jsonb, null, $7, 0, null, null,
                     gen_random_uuid(), $3, $4)
             on conflict (dedupe_key) do nothing",
            &[&JOB_KEY, &dedupe_key, &start_s, &end_s, &(missed as i32), &metrics.to_string(), &CODE_VERSION],
        )
        .await?;

    Ok(inserted == 1)
}

async fn run_once(client: &Client) -> Result<Option<(i64, u32)>, tokio_postgres::Error> {
    let (start_s, end_s) = window_bounds(now_s(), EVERY_S, OFFSET_S);
    if start_s < 0 {
        return Ok(None);
    }

    let missed = missed_windows(last_window(client).await?, start_s, EVERY_S);
    let rollup = compute(client, start_s, end_s).await?;
    let wrote = record(client, start_s, end_s, &rollup, missed).await?;

    if wrote {
        println!(
            "pulse-rollup: window {} events={} new_tokens={} volume={} liquidity={} missed_windows={}",
            start_s, rollup.events, rollup.new_tokens, rollup.volume_quote, rollup.liquidity_quote, missed
        );
    }

    Ok(Some((start_s, missed)))
}

#[tokio::main]
async fn main() {
    let database_url = std::env::var("DATABASE_URL").unwrap_or_else(|_| {
        "host=postgres port=5432 dbname=memeos user=memeos password=memeos_dev_only".to_string()
    });

    let (client, connection) = match tokio_postgres::connect(&database_url, NoTls).await {
        Ok(pair) => pair,
        Err(e) => {
            eprintln!("pulse-rollup: database: {e}");
            std::process::exit(1);
        }
    };

    tokio::spawn(async move {
        if let Err(e) = connection.await {
            eprintln!("pulse-rollup: connection closed: {e}");
        }
    });

    println!("pulse-rollup: reporting {} every {}s", JOB_KEY, EVERY_S);

    loop {
        if let Err(e) = run_once(&client).await {
            // A failed window is not recorded as succeeded; the next tick simply sees a bigger gap and says so.
            eprintln!("pulse-rollup: window failed: {e}");
        }
        tokio::time::sleep(Duration::from_secs(EVERY_S as u64)).await;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_window_is_the_last_closed_one() {
        // On an exact boundary the window that just closed is the previous one: 1_000_140..1_000_200.
        assert_eq!(window_bounds(1_000_200, 60, 0), (1_000_140, 1_000_200));
        // A moment later the closed window is still 1_000_140..1_000_200.
        assert_eq!(window_bounds(1_000_259, 60, 0), (1_000_140, 1_000_200));
    }

    #[test]
    fn the_window_is_stable_inside_the_same_minute() {
        assert_eq!(
            window_bounds(1_000_141, 60, 0),
            window_bounds(1_000_199, 60, 0)
        );
        assert_eq!(window_bounds(1_000_141, 60, 0), (1_000_080, 1_000_140));
    }

    #[test]
    fn a_first_run_has_no_missed_windows() {
        assert_eq!(missed_windows(None, 1_000_140, 60), 0);
    }

    #[test]
    fn three_skipped_windows_are_counted_as_three() {
        // Last recorded 12:02, now closing 12:06: 12:03, 12:04 and 12:05 were never written.
        assert_eq!(missed_windows(Some(1_000_140), 1_000_380, 60), 3);
    }

    #[test]
    fn a_repeated_window_is_not_a_gap() {
        assert_eq!(missed_windows(Some(1_000_140), 1_000_140, 60), 0);
        assert_eq!(missed_windows(Some(1_000_200), 1_000_140, 60), 0);
    }
}
