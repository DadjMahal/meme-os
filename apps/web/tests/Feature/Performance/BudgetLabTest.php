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
 * Block L — S-020, S-021, S-022 and S-023, rule L.
 *
 * One budget family (two runs on the same snapshot, order size 0.1 and 1 SOL), a second run at a smaller size that
 * never filled, and a decoy run whose latency differs so it must NOT join the family. The numbers are hand-computed
 * so the arithmetic is pinned, and the cost-breakdown test asserts that the components add up to the total.
 */
final class BudgetLabTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => Role::Analyst->value]);
    }

    /**
     * @param array<string,mixed> $over
     */
    private function completedRun(
        User $by,
        string $orderSize,
        string $finalCash,
        int $filled = 1,
        int $delayUs = 0,
        string $dataset = 'data/local/datasets/sweep.jsonl',
        array $over = [],
    ): string {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert(array_merge([
            'id' => $id,
            'mode' => 'historical_replay',
            'status' => 'completed',
            'environment' => 'paper',
            'dataset_ref' => $dataset,
            'config' => json_encode([
                'strategy' => ['kind' => 'mirror_wallet', 'wallet_id' => 'wallet:a', 'order_size_quote' => $orderSize],
                'latency' => ['added_delay_us' => $delayUs],
                'fill' => ['max_price_impact_bps' => 300, 'adverse_slippage_bps' => 50, 'network_fee_native' => '5000'],
                'start_cash_quote' => '10000000000',
            ]),
            'summary' => json_encode([
                'counters' => $filled === 0 ? ['rejected' => 4] : ['filled' => $filled],
                'final_cash_quote' => $finalCash,
                'events_total' => 50,
                'orders_total' => $filled === 0 ? 4 : $filled,
                'open_positions' => 0,
            ]),
            'result_hash' => str_repeat('e', 64),
            'requested_by' => $by->id,
            'correlation_id' => (string) Str::uuid(),
            'finished_at' => now()->subMinute(),
        ], $over));

        return $id;
    }

    private function order(string $runId, int $seq, string $side): string
    {
        $id = (string) Str::uuid();
        $t = '2026-12-01 10:00:00.000000+00';
        DB::table('paper_orders')->insert([
            'id' => $id, 'run_id' => $runId, 'order_seq' => $seq,
            'signal_event_id' => str_repeat('c', 64), 'pool_ref' => 'pool:demo', 'side' => $side,
            'amount_in' => '100000000', 'reason' => 'signal',
            't0' => $t, 't1' => $t, 't2' => $t, 't3' => $t, 't4' => $t, 't5' => $t, 't6' => $t,
        ]);

        return $id;
    }

    private function fill(string $orderId, array $over = []): void
    {
        DB::table('paper_fills')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'order_id' => $orderId,
            'status' => 'filled',
            'amount_in_used' => '100000000',
            'amount_out' => '50000000000',
            'trading_fee_in' => '300000',
            'adverse_buffer_out' => '100000000',
            'price_impact_bps' => 40,
            'network_fee_native' => '5000',
            'model_version' => 'cpmm-v1',
        ], $over));
    }

    public function test_the_ladder_lists_every_budget_of_one_family(): void
    {
        $analyst = $this->user();
        // 0.1 SOL order, +1 SOL P&L; 1.0 SOL order, +2 SOL P&L. Third run is tiny and never filled.
        $this->completedRun($analyst, '100000000', '11000000000', 1);
        $this->completedRun($analyst, '1000000000', '12000000000', 1);
        // A run at a different latency is a different family and must not appear.
        $this->completedRun($analyst, '500000000', '9900000000', 1, 250_000);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/budget/ladder')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $rows = collect($body['data']['rows'])->keyBy('budget_usd');

        $this->assertCount(2, $rows, 'only the two runs of the newest family');
        $this->assertSame('1.000000000', $rows['0.100000000']['net_pnl_usd']);
        // ROI is on the deployed amount: 1 SOL P&L on a 0.1 SOL order that filled once = 1000 %.
        $this->assertSame('1000.0', $rows['0.100000000']['net_roi']);
        $this->assertSame('2.000000000', $rows['1.000000000']['net_pnl_usd']);
        $this->assertSame('200.0', $rows['1.000000000']['net_roi']);
        $this->assertSame('yes', $rows['1.000000000']['executable']);
    }

    public function test_a_budget_where_nothing_filled_is_not_executable_and_has_no_roi(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '1000000', '10000000000', 0);

        Sanctum::actingAs($analyst);
        $row = $this->getJson('/api/v1/budget/ladder')->assertOk()->json('data.rows.0');

        $this->assertSame('no', $row['executable']);
        $this->assertNull($row['net_roi'], 'no fill means no ROI, not 0 %');
        $this->assertStringContainsString('rejected every order', (string) $row['reason']);
    }

    public function test_the_return_chart_mirrors_the_ladder(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '100000000', '11000000000', 1);
        $this->completedRun($analyst, '1000000000', '12000000000', 1);
        $this->completedRun($analyst, '2000000', '10000000000', 0);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/budget/return-chart')->assertOk()->json();

        $bars = collect($body['data']['bars'])->keyBy('label');
        $this->assertEqualsWithDelta(1000.0, $bars['0.100000000']['value'], 1e-9);
        $this->assertEqualsWithDelta(200.0, $bars['1.000000000']['value'], 1e-9);
        $this->assertNull($bars['0.002000000']['value'], 'no fill = null bar, never a zero bar');
        $this->assertSame('not executable', $bars['0.002000000']['note']);
    }

    public function test_the_cost_breakdown_components_add_up_to_the_total(): void
    {
        $analyst = $this->user();
        $runId = $this->completedRun($analyst, '1000000000', '12000000000', 2);

        // Buy: fee 300 000 quote; buffer 100 000 000 base at 100e6 quote / 50e9 base = 200 000 quote.
        $buy = $this->order($runId, 1, 'buy');
        $this->fill($buy);
        // Sell: fee 300 000 base at 50e9 quote / 100e6 base = 150 000 000 quote; buffer already quote.
        $sell = $this->order($runId, 2, 'sell');
        $this->fill($sell);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/budget/cost-breakdown')->assertOk()->json();
        $rows = collect($body['data']['rows'])->keyBy('cost');

        // fee = 300 000 + 150 000 000 = 150 300 000; buffer = 200 000 + 100 000 000 = 100 200 000; network 10 000.
        $this->assertSame('0.075150000', $rows['DEX fee']['per_trade_usd'], '150 300 000 lamports over two fills');
        $this->assertSame('0.050100000', $rows['Adverse buffer (slippage)']['per_trade_usd'], '100 200 000 over two fills');
        // Total per trade = 150 300 000 + 100 200 000 + 10 000 = 250 510 000 / 2 = 125 255 000 lamports.
        $this->assertSame('0.125255000', $rows['Total']['per_trade_usd']);

        $sum = (float) $rows['DEX fee']['per_trade_usd']
            + (float) $rows['Adverse buffer (slippage)']['per_trade_usd']
            + (float) $rows['Network fee']['per_trade_usd'];
        $this->assertEqualsWithDelta((float) $rows['Total']['per_trade_usd'], $sum, 1e-9, 'the parts sum to the total');
    }

    public function test_an_empty_store_answers_empty_shapes(): void
    {
        Sanctum::actingAs($this->user());

        $this->assertSame([], $this->getJson('/api/v1/budget/ladder')->assertOk()->json('data.rows'));
        $this->assertSame([], $this->getJson('/api/v1/budget/return-chart')->assertOk()->json('data.bars'));
        // The breakdown always has its four named rows; the values are null, not 0.
        $rows = $this->getJson('/api/v1/budget/cost-breakdown')->assertOk()->json('data.rows');
        $this->assertCount(4, $rows);
        $this->assertNull($rows[0]['per_trade_usd']);
        $this->assertSame([], $this->getJson('/api/v1/strategies/experiments')->assertOk()->json('data.rows'));
    }

    public function test_experiments_group_runs_and_carry_a_derived_gate(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '100000000', '11000000000', 1);
        $this->completedRun($analyst, '1000000000', '12000000000', 1);
        // A different snapshot is a different experiment.
        $this->completedRun($analyst, '100000000', '9000000000', 1, 0, 'data/local/datasets/other.jsonl');

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/strategies/experiments')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $this->assertCount(2, $body['data']['rows'], 'one row per snapshot + strategy + config');

        $gates = collect($body['data']['rows'])->pluck('gate')->all();
        $this->assertContains('pass', $gates);
        $this->assertContains('fail', $gates);
        $this->assertSame('2.000000000', collect($body['data']['rows'])->firstWhere('gate', 'pass')['net_pnl_sol']);
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/budget/ladder')->assertUnauthorized();
    }
}
