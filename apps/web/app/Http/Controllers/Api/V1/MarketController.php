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
}
