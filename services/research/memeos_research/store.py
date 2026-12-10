"""Writes the baseline-v0 output into `an_*` (ADR-0019: the research worker is their only writer).

The worker connects as `memeos_research`, which has INSERT/UPDATE on `an_metrics`, `an_scores`, `an_clusters`
and `an_alerts` and nothing else that matters here — a mistake in this module fails in PostgreSQL, not in a
review.
"""
import json
import os
from typing import Any, Dict, Iterable, List, Optional

BASELINE_VERSION = "baseline-v0"


def database_url() -> str:
    return os.environ.get(
        "DATABASE_URL",
        "host=postgres port=5432 dbname=memeos user=memeos password=memeos_dev_only",
    )


def _connect():
    import psycopg  # imported here so the pure analytics stay importable without the driver

    return psycopg.connect(database_url(), autocommit=False)


def load_events(limit: int = 200_000) -> List[dict]:
    """Every market event, oldest first. The analytics are a pure function of these rows."""
    with _connect() as conn, conn.cursor() as cur:
        cur.execute(
            """
            select event_id, source_id, source_event_id, revision, event_type, finality, chain_id,
                   asset_ref, pool_ref, wallet_ref, side, quantity, quote_amount,
                   reserve_quote, reserve_base, pool_fee_bps,
                   (extract(epoch from event_time) * 1000000)::bigint as event_time_us,
                   (extract(epoch from observed_at) * 1000000)::bigint as observed_at_us
              from market_events
             order by observed_at asc, event_id asc
             limit %s
            """,
            (limit,),
        )
        columns = [c.name for c in cur.description]
        rows = []
        for row in cur.fetchall():
            item = dict(zip(columns, row))
            for key in ("quantity", "quote_amount", "reserve_quote", "reserve_base"):
                if item.get(key) is not None:
                    item[key] = int(item[key])
            rows.append(item)
        return rows


def write_metrics(rows: Iterable[dict]) -> int:
    """Upsert `an_metrics` rows: subject/metric/window/version is the key."""
    written = 0
    with _connect() as conn, conn.cursor() as cur:
        for row in rows:
            cur.execute(
                """
                insert into an_metrics
                    (subject_type, subject_id, metric, value, scale, window_start_s, window_end_s,
                     components, score_version)
                values (%s, %s, %s, %s, %s, %s, %s, %s::jsonb, %s)
                on conflict (subject_type, subject_id, metric, window_start_s, window_end_s, score_version)
                do update set value = excluded.value, scale = excluded.scale,
                              components = excluded.components, computed_at = now()
                """,
                (
                    row["subject_type"], row["subject_id"], row["metric"],
                    None if row.get("value") is None else int(row["value"]),
                    row["scale"], int(row["window_start_s"]), int(row["window_end_s"]),
                    json.dumps(row.get("components") or {}), row.get("score_version", BASELINE_VERSION),
                ),
            )
            written += 1
        conn.commit()
    return written


def write_scores(rows: Iterable[dict]) -> int:
    written = 0
    with _connect() as conn, conn.cursor() as cur:
        for row in rows:
            cur.execute(
                """
                insert into an_scores (subject_type, subject_id, score, value, components, notes, score_version)
                values (%s, %s, %s, %s, %s::jsonb, %s::jsonb, %s)
                on conflict (subject_type, subject_id, score, score_version)
                do update set value = excluded.value, components = excluded.components,
                              notes = excluded.notes, computed_at = now()
                """,
                (
                    row["subject_type"], row["subject_id"], row["score"],
                    None if row.get("value") is None else int(row["value"]),
                    json.dumps(row.get("components") or {}),
                    json.dumps(row.get("notes") or []),
                    row.get("score_version", BASELINE_VERSION),
                ),
            )
            written += 1
        conn.commit()
    return written


def write_clusters(clusters: Iterable[dict]) -> int:
    written = 0
    with _connect() as conn, conn.cursor() as cur:
        for cluster in clusters:
            cur.execute(
                """
                insert into an_clusters
                    (cluster_key, signal, wallets, wallets_count, confidence, example_token_id, score_version)
                values (%s, %s, %s::jsonb, %s, %s, %s, %s)
                on conflict (cluster_key, signal, score_version)
                do update set wallets = excluded.wallets, wallets_count = excluded.wallets_count,
                              confidence = excluded.confidence, computed_at = now()
                """,
                (
                    cluster["cluster_key"], cluster["signal"], json.dumps(cluster["wallets"]),
                    int(cluster["wallets_count"]), cluster.get("confidence"),
                    cluster.get("example_token_id"), cluster.get("score_version", BASELINE_VERSION),
                ),
            )
            written += 1
        conn.commit()
    return written


def write_alerts(alerts: Iterable[dict]) -> int:
    """Alerts are append-only by `dedupe_key`: the same rule firing for the same window is one alert."""
    written = 0
    with _connect() as conn, conn.cursor() as cur:
        for alert in alerts:
            cur.execute(
                """
                insert into an_alerts
                    (rule_key, subject_type, subject_id, severity, title, body, facts, dedupe_key, score_version)
                values (%s, %s, %s, %s, %s, %s, %s::jsonb, %s, %s)
                on conflict (dedupe_key) do nothing
                """,
                (
                    alert["rule_key"], alert["subject_type"], alert["subject_id"], alert["severity"],
                    alert["title"], alert.get("body"), json.dumps(alert.get("facts") or {}),
                    alert["dedupe_key"], alert.get("score_version", BASELINE_VERSION),
                ),
            )
            written += cur.rowcount if cur.rowcount and cur.rowcount > 0 else 0
        conn.commit()
    return written
