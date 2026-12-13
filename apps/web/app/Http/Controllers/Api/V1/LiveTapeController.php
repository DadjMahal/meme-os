<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Sprint 04 — W-211 (last two mocks): the tape is the last canonical events we stored, the pipeline is
 * what the analytics tables know about each stage. Both read only what exists; an empty database gives an
 * empty tape, not a fabricated line.
 */
final class LiveTapeController
{
    public function tape(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::table('market_events')
            ->orderByDesc('observed_at')
            ->limit(12)
            ->get(['observed_at', 'event_type', 'pool_ref', 'asset_ref', 'wallet_ref', 'side', 'quote_amount']);

        $items = [];
        foreach ($rows as $row) {
            $subject = $this->symbol((string) ($row->asset_ref ?: $row->pool_ref ?: ''));
            $verb = str_replace('_', ' ', (string) $row->event_type);
            $amount = $row->quote_amount === null ? null : (int) $row->quote_amount;
            if ($amount !== null) {
                $verb .= ' ' . $row->side;
            }

            $items[] = [
                'at' => substr((string) $row->observed_at, 11, 8),
                'title' => trim($subject . ' · ' . $verb),
                'body' => $amount === null
                    ? 'no quote amount in the event'
                    : sprintf('%s SOL on %s', number_format($amount / 1e9, 4, '.', ''), (string) ($row->pool_ref ?? 'unknown pool')),
                'severity' => 'info',
                'tag' => 'onchain',
            ];
        }

        $latest = $rows->first()?->observed_at;

        return ResourceResponse::make(
            $registry,
            'market.tape',
            ['items' => $items],
            $latest === null ? null : new \DateTimeImmutable((string) $latest, new \DateTimeZone('UTC')),
            null,
            $items === [] ? 'no canonical events stored yet' : null,
        );
    }

    public function pipeline(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $detected = DB::table('market_events')->whereNotNull('pool_ref')->distinct()->count('pool_ref');
        $scored = DB::table('an_scores')->where('subject_type', 'token')->distinct()->count('subject_id');
        $simulated = DB::table('simulation_runs')->count();
        $watchlist = DB::table('an_scores')->where('subject_type', 'token')->where('score', 'safety')->where('value', '>=', 40)->distinct()->count('subject_id');
        $rejected = DB::table('an_alerts')->where('rule_key', 'like', 'risk%')->count();

        $latestMetric = DB::table('an_scores')->max('computed_at') ?? DB::table('an_metrics')->max('computed_at');

        $bars = [
            ['label' => 'Detected', 'value' => (int) $detected, 'note' => 'distinct pools in market_events'],
            ['label' => 'Scored', 'value' => (int) $scored, 'note' => 'tokens with a safety/momentum score'],
            ['label' => 'Paper-simulated', 'value' => (int) $simulated, 'note' => 'simulation runs, all environments are paper'],
            ['label' => 'Watchlist', 'value' => (int) $watchlist, 'note' => 'safety score at or above 40'],
            ['label' => 'Rejected', 'value' => (int) $rejected, 'note' => 'risk alerts raised against a token'],
        ];

        return ResourceResponse::make(
            $registry,
            'candidates.pipeline',
            ['x_label' => 'pipeline stage', 'y_label' => 'objects', 'bars' => $bars],
            $latestMetric === null ? null : new \DateTimeImmutable((string) $latestMetric, new \DateTimeZone('UTC')),
            null,
            $detected === 0 ? 'nothing has been ingested yet' : null,
        );
    }

    private function symbol(string $ref): string
    {
        if ($ref === '') {
            return 'unknown';
        }
        $tail = preg_replace('/^[a-z]+:/', '', $ref) ?: $ref;

        return strtoupper($tail);
    }
}
