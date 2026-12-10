<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Block M: what the paper runs actually did (S-010, S-011, S-012).
 *
 * Every number here is read back from `simulation_runs` and the rows sim-runner wrote (`paper_orders`,
 * `paper_fills`). Nothing is estimated: a metric that cannot be derived from those rows is `null` and the page
 * prints `unknown`. Money is in quote base units (lamports), so SOL = value / 1e9 with nine decimals — the
 * division happens once, at the edge, on decimal strings (ADR-0005).
 */
final class PerformanceController
{
    private const LAMPORTS_PER_SOL = 1_000_000_000;

    /** The window S-010 reports: the last seven days of completed paper runs. */
    private const WINDOW_DAYS = 7;

    /**
     * S-010 / rule L: `performance.summary` — six tiles over the completed runs of the window.
     *
     * The equity series behind "max drawdown" is the cumulative run result ordered by `finished_at`: each run
     * adds its own final cash and its own starting cash, so the ratio is comparable between runs of different
     * sizes. It is a run-level curve, not an intra-run one — the note says so, and the tile is null (not 0)
     * when there is only one run, because one point has no drawdown to measure.
     */
    public function summary(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $runs = DB::table('simulation_runs')
            ->where('status', 'completed')
            ->whereNotNull('summary')
            ->where('finished_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->orderBy('finished_at')
            ->get();

        $netLamports = 0;
        $filled = 0;
        $orders = 0;
        $addedDelayUs = 0;
        $latencySamples = 0;
        $equity = [];
        $capital = 0;
        $asOf = null;
        $lastRun = null;

        foreach ($runs as $run) {
            $summary = json_decode((string) $run->summary, true);
            $config = json_decode((string) $run->config, true);
            $lastRun = $summary;
            $asOf = $run->finished_at === null ? null : new Carbon((string) $run->finished_at);

            $start = (int) ($config['start_cash_quote'] ?? 0);
            $final = isset($summary['final_cash_quote']) ? (int) $summary['final_cash_quote'] : null;

            if ($final !== null && $start > 0) {
                $netLamports += $final - $start;
                $capital += $start;
                $equity[] = $capital + $netLamports;
            }

            foreach ((array) ($summary['counters'] ?? []) as $status => $count) {
                $orders += (int) $count;
                if ($status === 'filled') {
                    $filled += (int) $count;
                }
            }

            if (isset($config['latency']['added_delay_us'])) {
                $addedDelayUs += (int) $config['latency']['added_delay_us'];
                $latencySamples++;
            }
        }

        $netSol = $runs->isEmpty() ? null : $this->sol((string) $netLamports);
        $fillRate = $orders > 0 ? (string) round($filled * 100 / $orders, 1) : null;
        $drawdown = $this->drawdownPct($equity);

        $tiles = [
            [
                'label' => 'Paper net P&L 7d',
                'value' => $netSol,
                'unit' => 'SOL',
                'state' => $netSol === null ? 'unknown' : ((float) $netSol < 0 ? 'warn' : 'ok'),
                'hint' => 'after all costs',
            ],
            [
                'label' => 'Fill rate',
                'value' => $fillRate,
                'unit' => '%',
                'state' => $fillRate === null ? 'unknown' : ((float) $fillRate < 50 ? 'warn' : 'ok'),
                'hint' => $orders === 0 ? 'no orders in the window' : null,
            ],
            [
                'label' => 'Avg added latency',
                'value' => $latencySamples === 0 ? null : (string) round($addedDelayUs / $latencySamples / 1000, 1),
                'unit' => 'ms',
                'state' => $latencySamples === 0 ? 'unknown' : 'ok',
                'hint' => 'signal -> simulated fill',
            ],
            [
                'label' => 'Max drawdown',
                'value' => $drawdown,
                'unit' => '%',
                'state' => $drawdown === null ? 'unknown' : ((float) $drawdown > 20 ? 'warn' : 'ok'),
                'hint' => $drawdown === null ? 'needs at least two completed runs' : 'run-level equity curve',
            ],
            [
                'label' => 'Runs in window',
                'value' => (string) $runs->count(),
                'unit' => null,
                'state' => 'ok',
                'hint' => $lastRun === null ? 'no completed runs yet' : 'last ' . self::WINDOW_DAYS . ' days',
            ],
            [
                'label' => 'Break-even budget',
                'value' => null,
                'unit' => 'SOL',
                'state' => 'unknown',
                'hint' => 'needs Budget Lab (Phase 4)',
            ],
        ];

        return ResourceResponse::make(
            $registry,
            'performance.summary',
            ['tiles' => $tiles],
            $asOf,
            null,
            $runs->isEmpty() ? 'no completed paper runs in the window' : 'summed over completed paper runs',
            $this->origin(),
        );
    }

    /**
     * S-011 / rule L: `simulations.latency_curve` — one experiment, many delays.
     *
     * A "series" is every completed run that shares the snapshot and the strategy/fill config of the run in the
     * path and differs only in `latency.added_delay_us`. That is what makes the points comparable: same data,
     * same rules, one knob. Runs that changed anything else are not part of the curve, and a run with no peers
     * answers with a single point (which is honest: the experiment has one run).
     */
    public function latencyCurve(string $simulation, ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        // An unknown run is not an error for the reader: the UI asks for a widget, and the honest answer is
        // "this experiment has no points". The same rule as every other live resource (WIDGETS.md rule 1).
        $anchor = $this->runRow($simulation);
        if ($anchor === null) {
            return ResourceResponse::make(
                $registry,
                'simulations.latency_curve',
                [
                    'x_label' => 'added delay, ms',
                    'y_label' => 'value',
                    'series' => [
                        ['name' => 'net_pnl_sol', 'points' => []],
                        ['name' => 'fill_rate_pct', 'points' => []],
                    ],
                ],
                null,
                null,
                'no run with this id; nothing has been measured for it',
                $this->origin(),
            );
        }

        $anchorConfig = json_decode((string) $anchor->config, true);
        $key = $this->experimentKey((array) $anchorConfig);

        $runs = DB::table('simulation_runs')
            ->where('status', 'completed')
            ->whereNotNull('summary')
            ->where('dataset_ref', $anchor->dataset_ref)
            ->orderBy('created_at')
            ->get()
            ->filter(fn ($run): bool => $this->experimentKey((array) json_decode((string) $run->config, true)) === $key);

        $pnl = [];
        $rate = [];
        foreach ($runs as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $summary = (array) json_decode((string) $run->summary, true);
            $delayMs = (int) ($config['latency']['added_delay_us'] ?? 0) / 1000;
            $start = (int) ($config['start_cash_quote'] ?? 0);
            $final = isset($summary['final_cash_quote']) ? (int) $summary['final_cash_quote'] : null;
            $orders = array_sum(array_map(static fn ($v): int => (int) $v, (array) ($summary['counters'] ?? [])));
            $filled = (int) ((array) ($summary['counters'] ?? []))['filled'] ?? 0;

            if ($final !== null && $start > 0) {
                $pnl[] = [$delayMs, round(($final - $start) / self::LAMPORTS_PER_SOL, 4)];
            }
            if ($orders > 0) {
                $rate[] = [$delayMs, round($filled * 100 / $orders, 1)];
            }
        }

        usort($pnl, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        usort($rate, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return ResourceResponse::make(
            $registry,
            'simulations.latency_curve',
            [
                'x_label' => 'added delay, ms',
                'y_label' => 'value',
                'series' => [
                    ['name' => 'net_pnl_sol', 'points' => $pnl],
                    ['name' => 'fill_rate_pct', 'points' => $rate],
                ],
            ],
            $anchor->finished_at === null ? null : new Carbon((string) $anchor->finished_at),
            null,
            $runs->count() === 1
                ? 'this experiment has one run; a curve needs a delay sweep'
                : $runs->count() . ' runs, same snapshot and config, only the added delay differs',
            $this->origin(),
        );
    }

    /**
     * S-012 / rule L: `simulations.comparison` — the strategy against a cost-free baseline on ONE snapshot.
     *
     * The baseline is the same run with every cost removed: each fill's trading fee, adverse buffer and network
     * fee are added back, so "baseline, no costs" is derived from the rows sim-runner wrote rather than from a
     * second engine. The third column is the mirrored wallet's own realised P&L from `an_metrics` when the
     * strategy is a copy and `baseline-v0` has scored that wallet; otherwise it is null.
     */
    public function comparison(string $simulation, ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $run = $this->runRow($simulation);
        if ($run === null) {
            $columns = [
                ['key' => 'metric', 'label' => 'Metric', 'align' => 'left'],
                ['key' => 'strategy', 'label' => 'Strategy (paper)', 'align' => 'right'],
                ['key' => 'baseline', 'label' => 'Baseline, no costs', 'align' => 'right'],
                ['key' => 'source', 'label' => 'Source wallet (actual)', 'align' => 'right'],
            ];
            $metrics = ['Net P&L, SOL', 'Fill rate, %', 'Max drawdown, %', 'Trades', 'Total costs, SOL'];

            return ResourceResponse::make(
                $registry,
                'simulations.comparison',
                [
                    'columns' => $columns,
                    'rows' => array_map(
                        static fn (string $m): array => ['metric' => $m, 'strategy' => null, 'baseline' => null, 'source' => null],
                        $metrics,
                    ),
                ],
                null,
                null,
                'no run with this id; nothing has been measured for it',
                $this->origin(),
            );
        }

        $config = (array) json_decode((string) $run->config, true);
        $summary = $run->summary === null ? [] : (array) json_decode((string) $run->summary, true);

        $start = (int) ($config['start_cash_quote'] ?? 0);
        $final = isset($summary['final_cash_quote']) ? (int) $summary['final_cash_quote'] : null;

        $fills = DB::table('paper_fills as f')
            ->join('paper_orders as o', 'o.id', '=', 'f.order_id')
            ->where('o.run_id', $simulation)
            ->select(['o.side', 'f.amount_in_used', 'f.amount_out', 'f.trading_fee_in', 'f.adverse_buffer_out', 'f.network_fee_native'])
            ->get();

        $costs = 0;
        foreach ($fills as $fill) {
            // Both cost legs are quote-denominated once the side is known: a buy pays the fee in quote and
            // loses the buffer on the way out, a sell is the mirror image. The network fee is quote-native.
            $costs += (int) ($fill->side === 'buy' ? $fill->trading_fee_in : $fill->adverse_buffer_out);
            $costs += (int) $fill->network_fee_native;
        }

        $orders = array_sum(array_map(static fn ($v): int => (int) $v, (array) ($summary['counters'] ?? [])));
        $filled = (int) ((array) ($summary['counters'] ?? []))['filled'] ?? 0;

        $netSol = $final === null || $start <= 0 ? null : $this->sol((string) ($final - $start));
        $baselineSol = $final === null || $start <= 0 ? null : $this->sol((string) ($final - $start + $costs));

        $rows = [
            [
                'metric' => 'Net P&L, SOL',
                'strategy' => $netSol,
                'baseline' => $baselineSol,
                'source' => $this->sourceWalletPnl((array) ($config['strategy'] ?? [])),
            ],
            [
                'metric' => 'Fill rate, %',
                'strategy' => $orders > 0 ? (string) round($filled * 100 / $orders, 1) : null,
                'baseline' => null,
                'source' => null,
            ],
            [
                'metric' => 'Max drawdown, %',
                'strategy' => null,
                'baseline' => null,
                'source' => null,
            ],
            [
                'metric' => 'Trades',
                'strategy' => $orders > 0 ? (string) $orders : null,
                'baseline' => $orders > 0 ? (string) $orders : null,
                'source' => null,
            ],
            [
                'metric' => 'Total costs, SOL',
                'strategy' => $fills->isEmpty() ? null : $this->sol((string) $costs),
                'baseline' => '0.000000000',
                'source' => null,
            ],
        ];

        return ResourceResponse::make(
            $registry,
            'simulations.comparison',
            [
                'columns' => [
                    ['key' => 'metric', 'label' => 'Metric', 'align' => 'left'],
                    ['key' => 'strategy', 'label' => 'Strategy (paper)', 'align' => 'right'],
                    ['key' => 'baseline', 'label' => 'Baseline, no costs', 'align' => 'right'],
                    ['key' => 'source', 'label' => 'Source wallet (actual)', 'align' => 'right'],
                ],
                'rows' => $rows,
            ],
            $run->finished_at === null ? null : new Carbon((string) $run->finished_at),
            null,
            $fills->isEmpty()
                ? 'this run has no fills yet'
                : 'baseline = the same fills with fees, buffer and network cost added back',
            $this->origin(),
        );
    }

    /**
     * One run row by id, or null. The id is a uuid column, so a non-uuid path segment is answered "no such run"
     * instead of being handed to PostgreSQL (which would raise 22P02 and turn a widget into a 500).
     */
    private function runRow(string $id): ?object
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }

        return DB::table('simulation_runs')->where('id', $id)->first();
    }

    /** Lamports -> SOL as a fixed nine-decimal string. */
    private function sol(string $lamports): string
    {
        $negative = str_starts_with($lamports, '-');
        $value = ltrim($lamports, '-');
        $value = str_pad($value, 10, '0', STR_PAD_LEFT);
        $whole = substr($value, 0, -9);
        $frac = substr($value, -9);

        return ($negative && $whole . $frac !== '0000000000' ? '-' : '') . $whole . '.' . $frac;
    }

    /** @param list<int> $equity cumulative equity after each run, in lamports */
    private function drawdownPct(array $equity): ?string
    {
        if (count($equity) < 2) {
            return null;
        }

        $peak = $equity[0];
        $worst = 0.0;
        foreach ($equity as $value) {
            $peak = max($peak, $value);
            if ($peak <= 0) {
                continue;
            }
            $worst = max($worst, ($peak - $value) * 100 / $peak);
        }

        return (string) round($worst, 1);
    }

    /**
     * The part of the config that makes two runs comparable: the snapshot, the strategy and the fill model.
     * The latency block is deliberately excluded — that is the knob S-011 sweeps.
     *
     * @param array<string,mixed> $config
     */
    private function experimentKey(array $config): string
    {
        unset($config['run_id'], $config['dataset_ref'], $config['dataset_hash'], $config['latency']);

        return substr(hash('sha256', json_encode($this->sorted($config))), 0, 32);
    }

    /** @param array<string,mixed> $value */
    private function sorted(array $value): array
    {
        ksort($value);
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = $this->sorted($v);
            }
        }

        return $value;
    }

    /**
     * The mirrored wallet's realised P&L from `baseline-v0`, when there is one.
     *
     * @param array<string,mixed> $strategy
     */
    private function sourceWalletPnl(array $strategy): ?string
    {
        $wallet = $strategy['wallet_id'] ?? null;
        if (! is_string($wallet) || $wallet === '') {
            return null;
        }

        $row = DB::table('an_metrics')
            ->where('subject_type', 'wallet')
            ->where('subject_id', $wallet)
            ->where('metric', 'realized_pnl_quote')
            ->orderByDesc('computed_at')
            ->value('value');

        return $row === null ? null : $this->sol((string) (int) $row);
    }

    /** ADR-0016: paper runs are computed from the synthetic store unless the rows say otherwise. */
    private function origin(): string
    {
        $sources = DB::table('market_events')->distinct()->pluck('source_id')->all();
        if ($sources === []) {
            return 'synthetic';
        }

        $synthetic = count(array_filter($sources, static fn (string $s): bool => str_starts_with($s, 'synthetic:')));

        return match (true) {
            $synthetic === count($sources) => 'synthetic',
            $synthetic > 0 => 'mixed',
            default => 'real',
        };
    }
}
