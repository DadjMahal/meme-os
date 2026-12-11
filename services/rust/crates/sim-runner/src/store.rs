//! R-030 — the run's own rows in PostgreSQL: `paper_orders` and `paper_fills` (ADR-0019).
//!
//! sim-core stays a pure function; this module is the only place that touches the database, and it is written so
//! that writing the same run twice changes nothing:
//!
//!   * `paper_orders` is keyed by `(run_id, order_seq)`, and the insert is `ON CONFLICT DO NOTHING`;
//!   * `paper_fills` is keyed by `order_id`, same treatment;
//!   * therefore a redelivered command, or a crash between the insert and the ack, cannot duplicate a row.
//!
//! The counts returned here are what the `completed` event reports, so "rows in the DB == rows in the event" is
//! not a coincidence: it is the same number, read back from the table.

use meme_contracts::Side;
use sim_core::fill::FillStatus;
use sim_core::replay::{PaperOrderRecord, RunResult};
use tokio_postgres::Client;

/// Rows written for one run: (orders, fills).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Written {
    pub orders: i64,
    pub fills: i64,
}

/// Connect as `memeos_sim` — the role that is allowed to write these two tables and nothing else (ADR-0019).
pub async fn connect() -> Result<Client, String> {
    let url = std::env::var("DATABASE_URL")
        .unwrap_or_else(|_| "host=postgres port=5432 dbname=memeos".to_string());
    let config: tokio_postgres::Config = url.parse().map_err(|e| format!("DATABASE_URL: {}", e))?;
    let (client, connection) = config
        .connect(tokio_postgres::NoTls)
        .await
        .map_err(|e| e.to_string())?;
    // The connection object drives the socket; it must be polled for the client to work.
    tokio::spawn(async move {
        if let Err(e) = connection.await {
            eprintln!("sim-runner: database connection ended: {}", e);
        }
    });
    Ok(client)
}

fn timestamp(value: i64) -> String {
    // PostgreSQL wants ISO-8601 with a timezone; the engine works in microseconds since the epoch.
    let seconds = value.div_euclid(1_000_000);
    let micros = value.rem_euclid(1_000_000);
    let days = seconds.div_euclid(86_400);
    let secs_of_day = seconds.rem_euclid(86_400);
    let (y, m, d) = civil_from_days(days);
    format!(
        "{:04}-{:02}-{:02}T{:02}:{:02}:{:02}.{:06}+00:00",
        y,
        m,
        d,
        secs_of_day / 3600,
        (secs_of_day % 3600) / 60,
        secs_of_day % 60,
        micros
    )
}

/// Howard Hinnant's `civil_from_days` — no date-library dependency for one conversion.
fn civil_from_days(z: i64) -> (i64, u32, u32) {
    let z = z + 719_468;
    let era = if z >= 0 { z } else { z - 146_096 } / 146_097;
    let doe = (z - era * 146_097) as u64;
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let y = yoe as i64 + era * 400;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = (doy - (153 * mp + 2) / 5 + 1) as u32;
    let m = if mp < 10 { mp + 3 } else { mp - 9 } as u32;
    (if m <= 2 { y + 1 } else { y }, m, d)
}

fn side_name(side: Side) -> &'static str {
    match side {
        Side::Buy => "buy",
        Side::Sell => "sell",
    }
}

fn status_name(status: FillStatus) -> &'static str {
    match status {
        FillStatus::Filled => "filled",
        FillStatus::Partial => "partial",
        FillStatus::Rejected => "rejected",
        FillStatus::Failed => "failed",
        FillStatus::NoRoute => "no_route",
    }
}

/// Write the run's orders and fills. Idempotent: the same run written twice leaves the same row counts.
pub async fn write_run(
    client: &Client,
    run_id: &str,
    result: &RunResult,
) -> Result<Written, String> {
    let mut written = Written {
        orders: 0,
        fills: 0,
    };
    for (n, order) in result.orders.iter().enumerate() {
        // `order_seq` is 0-based in the engine and 1-based in the table (the first order is row 1).
        written.orders += insert_order(client, run_id, n as u64 + 1, order).await?;
        written.fills += insert_fill(client, run_id, n as u64 + 1, order).await?;
    }
    Ok(written)
}

async fn insert_order(
    client: &Client,
    run_id: &str,
    seq: u64,
    order: &PaperOrderRecord,
) -> Result<i64, String> {
    client
        .execute(
            "insert into paper_orders
                 (id, run_id, order_seq, signal_event_id, pool_ref, side, amount_in, reason,
                  t0, t1, t2, t3, t4, t5, t6)
             values (gen_random_uuid(), $1::text::uuid, $2, $3, $4, $5, $6::text::numeric, $7,
                     $8::text::timestamptz, $9::text::timestamptz, $10::text::timestamptz,
                     $11::text::timestamptz, $12::text::timestamptz, $13::text::timestamptz,
                     $14::text::timestamptz)
             on conflict (run_id, order_seq) do nothing",
            &[
                &run_id,
                &(seq as i64),
                &order.signal_event_id,
                &order.pool_id,
                &side_name(order.side),
                &order.amount_in.to_string(),
                &order.reason,
                &timestamp(order.ts.t0_us),
                &timestamp(order.ts.t1_us),
                &timestamp(order.ts.t2_us),
                &timestamp(order.ts.t3_us),
                &timestamp(order.ts.t4_us),
                &timestamp(order.ts.t5_us),
                &timestamp(order.ts.t6_us),
            ],
        )
        .await
        .map(|n| n as i64)
        .map_err(|e| format!("order {}: {}", seq, e))
}

async fn insert_fill(
    client: &Client,
    run_id: &str,
    seq: u64,
    order: &PaperOrderRecord,
) -> Result<i64, String> {
    client
        .execute(
            "insert into paper_fills
                 (id, order_id, status, reject_reason, amount_in_used, amount_out, trading_fee_in,
                  adverse_buffer_out, price_impact_bps, network_fee_native, quote_age_us, model_version, raw_quote)
             select gen_random_uuid(), o.id, $2, $3, $4::text::numeric, $5::text::numeric, $6::text::numeric,
                    $7::text::numeric, $8, $9::text::numeric, $10, $11, null::jsonb
               from paper_orders o
              where o.run_id = $1::text::uuid and o.order_seq = $12
             on conflict (order_id) do nothing",
            &[
                &run_id,
                &status_name(order.outcome.status),
                &order.outcome.reject_reason,
                &order.outcome.amount_in_used.to_string(),
                &order.outcome.amount_out.to_string(),
                &order.outcome.trading_fee_in.to_string(),
                &order.outcome.adverse_buffer_out.to_string(),
                &(order.outcome.price_impact_bps as i32),
                &order.outcome.network_fee_native.to_string(),
                &order.outcome.quote_age_us,
                &order.outcome.model_version,
                &(seq as i64),
            ],
        )
        .await
        .map(|n| n as i64)
        .map_err(|e| format!("fill {}: {}", seq, e))
}

/// Count what is actually in the database for this run — the number the acceptance compares.
pub async fn count_rows(client: &Client, run_id: &str) -> Result<Written, String> {
    let orders = client
        .query_one(
            "select count(*) from paper_orders where run_id = $1::text::uuid",
            &[&run_id],
        )
        .await
        .map_err(|e| e.to_string())?
        .get::<_, i64>(0);

    let fills = client
        .query_one(
            "select count(*) from paper_fills f join paper_orders o on o.id = f.order_id where o.run_id = $1::text::uuid",
            &[&run_id],
        )
        .await
        .map_err(|e| e.to_string())?
        .get::<_, i64>(0);

    Ok(Written { orders, fills })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn epoch_is_1970() {
        assert_eq!(timestamp(0), "1970-01-01T00:00:00.000000+00:00");
    }

    #[test]
    fn a_known_instant_matches_the_calendar() {
        // 2026-12-01T00:00:00Z
        assert_eq!(
            timestamp(1_796_083_200_000_000),
            "2026-12-01T00:00:00.000000+00:00"
        );
    }

    #[test]
    fn microseconds_survive_the_conversion() {
        assert_eq!(timestamp(1_500_000), "1970-01-01T00:00:01.500000+00:00");
    }

    #[test]
    fn a_leap_day_exists() {
        // 2028-02-29T17:20:00Z — a leap day, to prove the calendar branch rather than a day count.
        assert_eq!(
            timestamp(1_835_457_600_000_000),
            "2028-02-29T17:20:00.000000+00:00"
        );
    }

    #[test]
    fn statuses_match_the_table_comment() {
        assert_eq!(status_name(FillStatus::Filled), "filled");
        assert_eq!(status_name(FillStatus::NoRoute), "no_route");
        assert_eq!(side_name(Side::Buy), "buy");
        assert_eq!(side_name(Side::Sell), "sell");
    }
}
