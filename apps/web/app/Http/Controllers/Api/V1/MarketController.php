<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * D-010 / rule L: `market.pulse` from the event store, not from a fixture.
 *
 * The series is "events per hour" over the last six hours of observation time. The origin is derived from the
 * source ids of the rows that were actually read (ADR-0016): a feed made of synthetic events is labelled
 * `synthetic` even though the endpoint is live, and a mixed feed says `mixed`.
 */
final class MarketController
{
    private const HOURS = 6;

    public function pulse(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        // Six hourly buckets ending at the current hour; the oldest bucket is index 1 so the UI can label
        // them 1..6 without arithmetic.
        $rows = DB::select(
            "select to_char(date_trunc('hour', observed_at), 'YYYY-MM-DD HH24:00:00') as bucket, count(*) as events
               from market_events
              where observed_at >= date_trunc('hour', now()) - interval '5 hours'
              group by 1
              order by 1"
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row->bucket] = (int) $row->events;
        }

        $points = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $hour = now()->startOfHour()->subHours($offset);
            $key = $hour->format('Y-m-d H:i:s');
            $points[] = [6 - $offset, $counts[$key] ?? 0];
        }

        $sources = DB::table('market_events')->distinct()->pluck('source_id')->all();
        $synthetic = count(array_filter($sources, static fn (string $s): bool => str_starts_with($s, 'synthetic:')));
        $origin = match (true) {
            $sources === [] => 'real',
            $synthetic === count($sources) => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };

        $data = [
            'x_label' => 'hour',
            'y_label' => 'events',
            'series' => [
                ['name' => 'events', 'points' => $points],
            ],
        ];

        return ResourceResponse::make($registry, 'market.pulse', $data, null, null, 'last 6 hours of observation time', $origin);
    }

    /**
     * D-011 / rule L: `market.new_pools` — the pools that appeared most recently in the event store.
     *
     * A pool is "new" when its first event arrives; the row keeps the reserves of that first snapshot, so the
     * liquidity shown is the liquidity the pool was opened with and does not drift as the pool trades. Pools are
     * ordered by first observation, newest first, and the list is capped: it is a feed, not an inventory.
     */
    public function newPools(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::select(
            "with first_seen as (
                 select pool_ref, min(observed_at) as created_at
                   from market_events
                  where pool_ref is not null and pool_ref <> ''
                  group by pool_ref
             ),
             opening as (
                 select distinct on (pool_ref) pool_ref, asset_ref, reserve_quote, pool_fee_bps
                   from market_events
                  where event_type = 'pool_snapshot' and pool_ref is not null
                  order by pool_ref, observed_at
             ),
             source as (
                 select distinct on (pool_ref) pool_ref, source_id
                   from market_events
                  where pool_ref is not null
                  order by pool_ref, observed_at
             )
             select f.pool_ref, f.created_at, o.asset_ref, o.reserve_quote, o.pool_fee_bps, s.source_id
               from first_seen f
               left join opening o on o.pool_ref = f.pool_ref
               left join source s on s.pool_ref = f.pool_ref
              order by f.created_at desc, f.pool_ref
              limit 20"
        );

        $rowsOut = [];
        $synthetic = 0;
        foreach ($rows as $row) {
            $asset = (string) ($row->asset_ref ?? '');
            $symbol = strtoupper(preg_replace('/^[a-z]+:/', '', $asset) ?: $asset);
            $sol = $row->reserve_quote === null ? null : rtrim(rtrim(number_format(((float) $row->reserve_quote) / 1e9, 2, '.', ''), '0'), '.');

            if (str_starts_with((string) $row->source_id, 'synthetic:')) {
                $synthetic++;
            }

            $rowsOut[] = [
                'pool_id' => (string) $row->pool_ref,
                'pair' => $symbol === '' ? 'unknown' : $symbol . '/SOL',
                'model' => 'cpmm',
                'liquidity_sol' => $sol ?? '0',
                'fee_bps' => $row->pool_fee_bps === null ? null : (string) $row->pool_fee_bps,
                'created_at' => $row->created_at === null ? null : (new \DateTimeImmutable((string) $row->created_at, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        $origin = match (true) {
            $rowsOut === [] => 'real',
            $synthetic === count($rowsOut) => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };

        $data = [
            'columns' => [
                ['key' => 'pool_id', 'label' => 'Pool', 'align' => 'left'],
                ['key' => 'pair', 'label' => 'Pair', 'align' => 'left'],
                ['key' => 'model', 'label' => 'Model', 'align' => 'left'],
                ['key' => 'liquidity_sol', 'label' => 'Liquidity, SOL', 'align' => 'right'],
                ['key' => 'fee_bps', 'label' => 'Fee, bps', 'align' => 'right'],
                ['key' => 'created_at', 'label' => 'Created', 'align' => 'left'],
            ],
            'rows' => $rowsOut,
        ];

        $asOf = $rowsOut === [] ? null : new \DateTimeImmutable($rowsOut[0]['created_at']);

        return ResourceResponse::make($registry, 'market.new_pools', $data, $asOf, null, 'pools by first observation, newest first', $origin);
    }

    /**
     * D-012 / rule L: `market.liquidity_changes` — how much quoted liquidity each pool gained or lost in the
     * last hour of the feed.
     *
     * "The last hour" is measured against the newest snapshot in the store, not against the wall clock: the
     * synthetic feed runs on its own clock (ADR-0015), and a demo pool whose newest event carries an old
     * timestamp would otherwise always read as unchanged. A pool with a single snapshot has no comparison and is
     * reported with a null change and a note, never as 0 %.
     */
    public function liquidityChanges(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::select(
            "with newest as (
                 select pool_ref, max(observed_at) as at
                   from market_events
                  where event_type = 'pool_snapshot' and pool_ref is not null and reserve_quote is not null
                  group by pool_ref
             ),
             current as (
                 select distinct on (n.pool_ref) n.pool_ref, n.at, e.reserve_quote, e.source_id
                   from newest n
                   join market_events e
                     on e.pool_ref = n.pool_ref
                    and e.event_type = 'pool_snapshot'
                    and e.observed_at = n.at
                  order by n.pool_ref, e.event_id
             ),
             past as (
                 select distinct on (c.pool_ref) c.pool_ref, e.reserve_quote as past_reserve
                   from current c
                   join market_events e
                     on e.pool_ref = c.pool_ref
                    and e.event_type = 'pool_snapshot'
                    and e.reserve_quote is not null
                    and e.observed_at <= c.at - interval '1 hour'
                  order by c.pool_ref, e.observed_at desc, e.event_id
             )
             select c.pool_ref, c.reserve_quote, c.source_id, p.past_reserve
               from current c
               left join past p on p.pool_ref = c.pool_ref"
        );

        $bars = [];
        $synthetic = 0;
        $newest = null;
        foreach ($rows as $row) {
            $pool = (string) $row->pool_ref;
            $label = strtoupper(preg_replace('/^[a-z]+:/', '', $pool) ?: $pool);
            $now = (float) $row->reserve_quote;
            $past = $row->past_reserve === null ? null : (float) $row->past_reserve;

            $value = null;
            $note = null;
            if ($past === null) {
                $note = 'no snapshot an hour before the newest one';
            } elseif ($past <= 0.0) {
                $note = 'the pool was empty an hour ago';
            } else {
                $value = round(($now - $past) / $past * 100, 1);
            }

            if (str_starts_with((string) $row->source_id, 'synthetic:')) {
                $synthetic++;
            }

            $bars[] = ['label' => $label, 'value' => $value, 'note' => $note];
        }

        usort($bars, static fn (array $a, array $b): int => [$b['value'] ?? -INF, $a['label']] <=> [$a['value'] ?? -INF, $b['label']]);

        $origin = match (true) {
            $bars === [] => 'real',
            $synthetic === count($bars) => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };

        $data = [
            'x_label' => 'pool',
            'y_label' => 'change, %',
            'bars' => $bars,
        ];

        return ResourceResponse::make($registry, 'market.liquidity_changes', $data, null, null, 'change of quoted reserves over the last hour of the feed', $origin);
    }

    /**
     * W-020 / rule L: `market.tokens` — one row per token that has a pool in the event store.
     *
     * Liquidity is the newest quoted reserve of the token's pool, volume is the quoted amount swapped in the last
     * hour of the feed. `safety` stays null on purpose: the score belongs to `baseline-v0` (block N), and a number
     * invented in a controller would look exactly like a measurement on screen.
     */
    public function tokens(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::select(
            "with feed as (
                 select max(observed_at) as at from market_events
             ),
             first_seen as (
                 select asset_ref, min(observed_at) as seen_at, max(source_id) as source_id
                   from market_events
                  where asset_ref is not null and asset_ref <> ''
                  group by asset_ref
             ),
             newest_snapshot as (
                 select distinct on (pool_ref) pool_ref, asset_ref, reserve_quote, observed_at
                   from market_events
                  where event_type = 'pool_snapshot' and reserve_quote is not null and asset_ref is not null
                  order by pool_ref, observed_at desc, event_id
             ),
             volume as (
                 select asset_ref, sum(quote_amount) as vol
                   from market_events
                  where event_type = 'swap'
                    and quote_amount is not null
                    and asset_ref is not null
                    and observed_at > (select at from feed) - interval '1 hour'
                  group by asset_ref
             ),
             holders as (
                 select asset_ref, count(distinct wallet_ref) as holders
                   from market_events
                  where asset_ref is not null and wallet_ref is not null
                  group by asset_ref
             )
             select f.asset_ref, f.seen_at, f.source_id, n.reserve_quote, v.vol, h.holders
               from first_seen f
               left join newest_snapshot n on n.asset_ref = f.asset_ref
               left join volume v on v.asset_ref = f.asset_ref
               left join holders h on h.asset_ref = f.asset_ref
              order by f.seen_at desc, f.asset_ref
              limit 50"
        );

        $feedAt = DB::selectOne('select max(observed_at) as at from market_events')->at ?? null;
        $feedAtTs = $feedAt === null ? null : (new \DateTimeImmutable((string) $feedAt, new \DateTimeZone('UTC')))->getTimestamp();

        $out = [];
        $synthetic = 0;
        foreach ($rows as $row) {
            $asset = (string) $row->asset_ref;
            $symbol = strtoupper(preg_replace('/^[a-z]+:/', '', $asset) ?: $asset);

            $seenTs = (new \DateTimeImmutable((string) $row->seen_at, new \DateTimeZone('UTC')))->getTimestamp();
            $ageSeconds = $feedAtTs === null ? 0 : max(0, $feedAtTs - $seenTs);
            $age = match (true) {
                $ageSeconds < 3600 => intdiv($ageSeconds, 60) . ' min',
                $ageSeconds < 86400 => intdiv($ageSeconds, 3600) . ' h',
                default => intdiv($ageSeconds, 86400) . ' d',
            };

            if (str_starts_with((string) $row->source_id, 'synthetic:')) {
                $synthetic++;
            }

            $out[] = [
                'token_id' => $asset,
                'symbol' => $symbol,
                'age' => $age,
                'liquidity_sol' => $row->reserve_quote === null ? null : rtrim(rtrim(number_format(((float) $row->reserve_quote) / 1e9, 1, '.', ''), '0'), '.'),
                'volume_1h_sol' => $row->vol === null ? '0' : rtrim(rtrim(number_format(((float) $row->vol) / 1e9, 1, '.', ''), '0'), '.'),
                'holders' => $row->holders === null ? '0' : (string) $row->holders,
                'safety' => null,
                'state' => $ageSeconds < 3600 ? 'new' : 'watch',
            ];
        }

        $origin = match (true) {
            $out === [] => 'real',
            $synthetic === count($out) => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };

        $data = [
            'columns' => [
                ['key' => 'token_id', 'label' => 'Token', 'align' => 'left'],
                ['key' => 'symbol', 'label' => 'Symbol', 'align' => 'left'],
                ['key' => 'age', 'label' => 'Age', 'align' => 'left'],
                ['key' => 'liquidity_sol', 'label' => 'Liquidity, SOL', 'align' => 'right'],
                ['key' => 'volume_1h_sol', 'label' => 'Volume 1h, SOL', 'align' => 'right'],
                ['key' => 'holders', 'label' => 'Holders', 'align' => 'right'],
                ['key' => 'safety', 'label' => 'Safety 0-100', 'align' => 'right'],
                ['key' => 'state', 'label' => 'State', 'align' => 'left'],
            ],
            'rows' => $out,
        ];

        return ResourceResponse::make(
            $registry,
            'market.tokens',
            $data,
            $feedAt === null ? null : new \DateTimeImmutable((string) $feedAt, new \DateTimeZone('UTC')),
            null,
            'safety is null until baseline-v0 scores tokens (block N)',
            $origin
        );
    }
}
