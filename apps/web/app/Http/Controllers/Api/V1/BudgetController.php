<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Simulations\Money;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Block L — the Budget Lab (`budget.ladder`, `budget.return_chart`, `budget.cost_breakdown`).
 *
 * A "budget family" is the set of runs that share one snapshot, one strategy and one fill/latency config and differ
 * only in how much the strategy puts into an order (`strategy.order_size_quote`). That is the only budget knob
 * `sim-core` has, and the lab is built on it rather than on a hypothetical one: a run that changed anything else
 * belongs to a different experiment and is not mixed into the ladder.
 *
 * The baseline of every number here is the rows sim-runner wrote (`paper_orders`, `paper_fills`) plus the run's own
 * summary. Nothing is estimated, and a budget at which nothing filled is reported as not executable with the reason,
 * not as a zero result.
 */
final class BudgetController
{
    /** `budget.ladder` — one row per budget of the newest family. */
    public function ladder(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $family = $this->newestFamily();
        $rows = [];

        foreach ($this->onePerBudget($family['runs']) as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $summary = $run->summary === null ? [] : (array) json_decode((string) $run->summary, true);
            $budget = (string) ($config['strategy']['order_size_quote'] ?? '0');
            $filled = (int) (((array) ($summary['counters'] ?? []))['filled'] ?? 0);
            $pnl = $this->netPnl($config, $summary);
            $deployed = bcmul($budget, (string) $filled, 0);

            $rows[] = [
                'budget_usd' => Money::sol($budget),
                'net_pnl_usd' => $pnl === null ? null : Money::sol($pnl),
                'net_roi' => $pnl === null || $filled === 0 ? null : $this->headroomPct($pnl, $deployed),
                'executable' => $filled === 0 ? 'no' : 'yes',
                'reason' => $filled === 0
                    ? 'no fill at this size: the impact or price rule rejected every order'
                    : null,
            ];
        }

        return ResourceResponse::make(
            $registry,
            'budget.ladder',
            [
                'columns' => [
                    ['key' => 'budget_usd', 'label' => 'Budget, SOL', 'align' => 'right'],
                    ['key' => 'net_pnl_usd', 'label' => 'Net P&L, SOL', 'align' => 'right'],
                    ['key' => 'net_roi', 'label' => 'Net ROI, %', 'align' => 'right'],
                    ['key' => 'executable', 'label' => 'Executable', 'align' => 'left'],
                    ['key' => 'reason', 'label' => 'Reason', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            $family['as_of'],
            null,
            $family['runs'] === []
                ? 'no budget sweep has been run yet: start the same strategy on one snapshot at several order sizes'
                : 'one snapshot, one strategy, only the order size differs; ROI is on the deployed amount',
            $this->origin(),
        );
    }

    /** `budget.return_chart` — the same family as net ROI bars. */
    public function returnChart(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $family = $this->newestFamily();
        $bars = [];

        foreach ($this->onePerBudget($family['runs']) as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $summary = $run->summary === null ? [] : (array) json_decode((string) $run->summary, true);
            $budget = (string) ($config['strategy']['order_size_quote'] ?? '0');
            $filled = (int) (((array) ($summary['counters'] ?? []))['filled'] ?? 0);
            $pnl = $this->netPnl($config, $summary);
            $roi = $pnl === null || $filled === 0 ? null : $this->headroomPct($pnl, bcmul($budget, (string) $filled, 0));

            $bars[] = [
                'label' => Money::sol($budget),
                'value' => $roi === null ? null : (float) $roi,
                'note' => $roi === null ? 'not executable' : null,
            ];
        }

        return ResourceResponse::make(
            $registry,
            'budget.return_chart',
            ['x_label' => 'budget, SOL', 'y_label' => 'net ROI, %', 'bars' => $bars],
            $family['as_of'],
            null,
            $bars === [] ? 'no budget sweep yet' : 'same runs as the ladder; a bar without a fill is null, not 0',
            $this->origin(),
        );
    }

    /**
     * `budget.cost_breakdown` — where the money went, from the fills themselves.
     *
     * The three components are the ones the fill model actually charges: the DEX fee, the adverse buffer (slippage)
     * and the network fee. Their sum is the total, and the test pins that. Price impact is not a fourth row: cpmm-v1
     * already applies it inside `amount_out`, so charging it again here would count it twice — the note says so.
     */
    public function costBreakdown(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $family = $this->newestFamily();
        $runIds = array_map(static fn ($run): string => (string) $run->id, $family['runs']);

        $fills = $runIds === [] ? collect() : DB::table('paper_fills as f')
            ->join('paper_orders as o', 'o.id', '=', 'f.order_id')
            ->whereIn('o.run_id', $runIds)
            ->select(['o.side', 'f.amount_in_used', 'f.amount_out', 'f.trading_fee_in', 'f.adverse_buffer_out', 'f.network_fee_native'])
            ->get();

        $totals = ['dex_fee' => '0', 'buffer' => '0', 'network_fee' => '0', 'total' => '0'];
        $gross = '0';
        foreach ($fills as $fill) {
            $parts = Money::fillComponents($fill);
            foreach ($totals as $key => $value) {
                $totals[$key] = bcadd($value, $parts[$key], 0);
            }
            // Gross = what was sent in, in quote: a buy is already quote, a sell is converted at its own price.
            $gross = bcadd($gross, (string) $fill->side === 'buy'
                ? (string) $fill->amount_in_used
                : Money::baseToQuote((string) $fill->amount_in_used, (string) $fill->amount_out, (string) $fill->amount_in_used), 0);
        }

        $count = $fills->count();
        $rows = [];
        $labels = [
            'dex_fee' => 'DEX fee',
            'network_fee' => 'Network fee',
            'buffer' => 'Adverse buffer (slippage)',
        ];

        foreach ($labels as $key => $label) {
            $rows[] = [
                'cost' => $label,
                'per_trade_usd' => $count === 0 ? null : Money::sol(bcdiv($totals[$key], (string) $count, 0) ?: '0'),
                'share_of_gross' => $count === 0 ? null : $this->headroomPct($totals[$key], $gross),
            ];
        }

        $rows[] = [
            'cost' => 'Total',
            'per_trade_usd' => $count === 0 ? null : Money::sol(bcdiv($totals['total'], (string) $count, 0) ?: '0'),
            'share_of_gross' => $count === 0 ? null : $this->headroomPct($totals['total'], $gross),
        ];

        return ResourceResponse::make(
            $registry,
            'budget.cost_breakdown',
            [
                'columns' => [
                    ['key' => 'cost', 'label' => 'Cost item', 'align' => 'left'],
                    ['key' => 'per_trade_usd', 'label' => 'Per trade, SOL', 'align' => 'right'],
                    ['key' => 'share_of_gross', 'label' => 'Share of gross, %', 'align' => 'right'],
                ],
                'rows' => $rows,
            ],
            $family['as_of'],
            null,
            $count === 0
                ? 'this family has no fills yet'
                : 'fee + buffer + network = total; price impact is already inside amount_out, so it is not a fourth row',
            $this->origin(),
        );
    }

    /**
     * The newest budget family: completed runs that share everything except the order size.
     *
     * @return array{runs: list<object>, as_of: \DateTimeInterface|null}
     */
    private function newestFamily(): array
    {
        $runs = DB::table('simulation_runs')
            ->where('status', 'completed')
            ->whereNotNull('summary')
            ->orderBy('created_at')
            ->get();

        $families = [];
        foreach ($runs as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $families[$this->familyKey($config)][] = $run;
        }

        // The newest family = the one whose latest run is the newest; ties go to the larger family, then the key, so
        // the choice is stable rather than dependent on iteration order.
        $best = null;
        foreach ($families as $key => $members) {
            $latest = max(array_map(static fn ($r): string => (string) $r->created_at, $members));
            if (
                $best === null
                || $latest > $best['latest']
                || ($latest === $best['latest'] && count($members) > count($best['runs']))
                || ($latest === $best['latest'] && count($members) === count($best['runs']) && $key < $best['key'])
            ) {
                $best = ['key' => $key, 'latest' => $latest, 'runs' => $members];
            }
        }

        $ordered = $best === null ? [] : $best['runs'];
        usort($ordered, static fn ($a, $b): int => (int) ((array) json_decode((string) $a->config, true))['strategy']['order_size_quote']
            <=> (int) ((array) json_decode((string) $b->config, true))['strategy']['order_size_quote']);

        $asOf = $best === null ? null : new Carbon($best['latest']);

        return ['runs' => $ordered, 'as_of' => $asOf];
    }

    /**
     * One run per budget: a ladder has one rung per budget, so a second run at the same size replaces the first
     * instead of repeating it. The newest run wins — the caller passes the family ordered by `created_at`.
     *
     * @param list<object> $runs
     * @return list<object>
     */
    private function onePerBudget(array $runs): array
    {
        $byBudget = [];
        foreach ($runs as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $size = (string) ($config['strategy']['order_size_quote'] ?? '0');
            $byBudget[$size] = $run;
        }

        // Numeric order of the budgets themselves (array keys arrive as strings).
        uksort($byBudget, static fn ($a, $b): int => bccomp((string) $a, (string) $b, 0));

        return array_values($byBudget);
    }

    /**
     * Everything that makes two runs comparable. The order size is the knob and is excluded; latency is kept,
     * because two runs at different latencies are not the same experiment.
     *
     * @param array<string,mixed> $config
     */
    private function familyKey(array $config): string
    {
        unset($config['run_id'], $config['dataset_ref'], $config['dataset_hash'], $config['strategy']['order_size_quote']);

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

    /** @return string|null net P&L in quote lamports */
    private function netPnl(array $config, array $summary): ?string
    {
        $start = (string) ($config['start_cash_quote'] ?? '0');
        $final = isset($summary['final_cash_quote']) ? (string) $summary['final_cash_quote'] : null;

        if ($final === null || $start === '0') {
            return null;
        }

        return bcsub($final, $start, 0);
    }

    /**
     * part / whole as a percentage with one decimal, in integer arithmetic.
     *
     * `part * 1000 / whole` is the percentage times ten; splitting the last digit off keeps the value exact for any
     * lamport amount instead of losing it to a float.
     */
    private function headroomPct(string $part, string $whole): ?string
    {
        if (bccomp($whole, '0', 0) <= 0) {
            return null;
        }

        $scaled = bcdiv(bcmul($part, '1000', 0), $whole, 0);
        $negative = str_starts_with($scaled, '-');
        $digits = str_pad(ltrim($scaled, '-'), 2, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '') . substr($digits, 0, -1) . '.' . substr($digits, -1);
    }

    /** ADR-0016: the paper runs are computed from the synthetic store unless the rows say otherwise. */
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
