<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * S-011 / S-012, rule L.
 *
 * S-011: three runs on ONE snapshot, differing only in `latency.added_delay_us`. They must appear as one
 * experiment, ordered by delay; a fourth run that changed the strategy must not appear in the curve at all.
 * S-012: the comparison table reads the fills of one run: strategy net P&L, the same fills with the costs added
 * back as the baseline, and the mirrored wallet's own P&L from `an_metrics` as the third column.
 */
final class SimulationCurvesLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => Role::Analyst->value]);
    }

    /** @param array<string,mixed> $over */
    private function completedRun(
        User $by,
        string $datasetRef,
        int $delayUs,
        string $wallet,
        string $finalCash,
        string $startCash = '10000000000',
        array $over = [],
    ): string {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert(array_merge([
            'id' => $id,
            'mode' => 'historical_replay',
            'status' => 'completed',
            'environment' => 'paper',
            'dataset_ref' => $datasetRef,
            'config' => json_encode([
                'strategy' => ['kind' => 'mirror_wallet', 'wallet_id' => $wallet, 'order_size_quote' => '1000000'],
                'latency' => ['added_delay_us' => $delayUs],
                'start_cash_quote' => $startCash,
            ]),
            'summary' => json_encode([
                'counters' => ['filled' => 3, 'rejected' => 1],
                'final_cash_quote' => $finalCash,
                'events_total' => 100,
                'orders_total' => 4,
                'open_positions' => 0,
            ]),
            'result_hash' => str_repeat('b', 64),
            'requested_by' => $by->id,
            'correlation_id' => (string) Str::uuid(),
            'finished_at' => now()->subHour(),
        ], $over));

        return $id;
    }

    private function order(string $runId, int $seq, string $side): string
    {
        $id = (string) Str::uuid();
        $t = '2026-12-01 10:00:00.000000+00';
        DB::table('paper_orders')->insert([
            'id' => $id,
            'run_id' => $runId,
            'order_seq' => $seq,
            'signal_event_id' => str_repeat('c', 64),
            'pool_ref' => 'pool:demo',
            'side' => $side,
            'amount_in' => '1000000',
            'reason' => 'signal',
            't0' => $t,
            't1' => $t,
            't2' => $t,
            't3' => $t,
            't4' => $t,
            't5' => $t,
            't6' => $t,
        ]);

        return $id;
    }

    /** @param array<string,string> $over */
    private function fill(string $orderId, array $over = []): void
    {
        DB::table('paper_fills')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'order_id' => $orderId,
            'status' => 'filled',
            'amount_in_used' => '1000000',
            'amount_out' => '990000',
            'trading_fee_in' => '3000',
            'adverse_buffer_out' => '2000',
            'price_impact_bps' => 42,
            'network_fee_native' => '5000',
            'model_version' => 'cpmm-v1',
        ], $over));
    }

    public function test_the_latency_curve_is_one_experiment_sorted_by_delay(): void
    {
        $analyst = $this->user();
        $dataset = 'data/local/datasets/abc.jsonl';

        $slowest = $this->completedRun($analyst, $dataset, 400_000, 'wallet:a', '11000000000');
        $this->completedRun($analyst, $dataset, 0, 'wallet:a', '12000000000');
        $this->completedRun($analyst, $dataset, 100_000, 'wallet:a', '11500000000');
        // Same snapshot, different strategy: not part of the experiment.
        $this->completedRun($analyst, $dataset, 200_000, 'wallet:b', '10000000000');

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/simulations/' . $slowest . '/latency-curve')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $this->assertSame('simulations.latency_curve', $body['meta']['resource']);

        $pnl = collect($body['data']['series'])->firstWhere('name', 'net_pnl_sol');
        // JSON has no float/int distinction: 2.0 arrives as 2, 1.5 stays 1.5.
        $this->assertSame([[0, 2], [100, 1.5], [400, 1]], $pnl['points']);
        $this->assertStringContainsString('3 runs', (string) $body['meta']['notes']);
    }

    public function test_a_run_without_peers_answers_with_its_own_point_and_says_so(): void
    {
        $analyst = $this->user();
        $only = $this->completedRun($analyst, 'data/local/datasets/solo.jsonl', 0, 'wallet:a', '10500000000');

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/simulations/' . $only . '/latency-curve')->assertOk()->json();

        $pnl = collect($body['data']['series'])->firstWhere('name', 'net_pnl_sol');
        $this->assertSame([[0, 0.5]], $pnl['points']);
        $this->assertSame('live', $body['meta']['source']);
        $this->assertStringContainsString('one run', (string) $body['meta']['notes']);
    }

    public function test_a_run_that_lost_money_against_its_baseline_shows_both(): void
    {
        $analyst = $this->user();
        $runId = $this->completedRun($analyst, 'data/local/datasets/loss.jsonl', 0, 'wallet:a', '9800000000');
        $buy = $this->order($runId, 1, 'buy');
        $this->fill($buy);

        Sanctum::actingAs($analyst);
        $rows = collect($this->getJson('/api/v1/simulations/' . $runId . '/comparison')->assertOk()->json('data.rows'))
            ->keyBy('metric');

        // -0.2 SOL strategy; 3 000 fee + 5 000 network added back = +8 000 lamports of costs.
        $this->assertSame('-0.200000000', $rows['Net P&L, SOL']['strategy']);
        $this->assertSame('-0.199992000', $rows['Net P&L, SOL']['baseline']);
        $this->assertNull($rows['Net P&L, SOL']['source'], 'no wallet in an_metrics for a non-copy strategy');
    }

    public function test_an_unknown_run_is_an_empty_curve_not_a_500(): void
    {
        Sanctum::actingAs($this->user());

        $body = $this->getJson('/api/v1/simulations/demo-id/latency-curve')->assertOk()->json();
        $this->assertSame([], $body['data']['series'][0]['points']);

        $table = $this->getJson('/api/v1/simulations/demo-id/comparison')->assertOk()->json();
        $this->assertCount(5, $table['data']['rows']);
        $this->assertNull($table['data']['rows'][0]['strategy']);
    }

    public function test_the_comparison_adds_the_costs_back_for_the_baseline(): void
    {
        $analyst = $this->user();
        $runId = $this->completedRun($analyst, 'data/local/datasets/cmp.jsonl', 0, 'wallet:whale', '9500000000');

        // buy: costs = trading fee (quote) + network fee; sell: costs = adverse buffer + network fee.
        $buy = $this->order($runId, 1, 'buy');
        $this->fill($buy);
        $sell = $this->order($runId, 2, 'sell');
        $this->fill($sell);

        DB::table('an_metrics')->insert([
            'subject_type' => 'wallet',
            'subject_id' => 'wallet:whale',
            'metric' => 'realized_pnl_quote',
            'value' => '2500000000',
            'scale' => 'quote_lamports',
            'window_start_s' => 0,
            'window_end_s' => 1000,
            'score_version' => 'baseline-v0',
        ]);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/simulations/' . $runId . '/comparison')->assertOk()->json();

        $rows = collect($body['data']['rows'])->keyBy('metric');

        // -0.5 SOL strategy; costs 3 000 (buy fee) + 5 000 (buy network) + 2 000 (sell buffer) + 5 000
        // (sell network) = 15 000 lamports, added back for the no-cost baseline.
        $this->assertSame('-0.500000000', $rows['Net P&L, SOL']['strategy']);
        $this->assertSame('-0.499985000', $rows['Net P&L, SOL']['baseline']);
        $this->assertSame('2.500000000', $rows['Net P&L, SOL']['source'], 'the mirrored wallet, from an_metrics');
        $this->assertSame('0.000015000', $rows['Total costs, SOL']['strategy']);
        $this->assertSame('0.000000000', $rows['Total costs, SOL']['baseline']);
        $this->assertSame('75', $rows['Fill rate, %']['strategy'], '3 of 4 orders');
        $this->assertSame('4', $rows['Trades']['strategy']);
        $this->assertNull($rows['Max drawdown, %']['strategy'], 'not derivable from one run');
    }
}
