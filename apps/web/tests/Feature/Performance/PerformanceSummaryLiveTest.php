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
 * S-010, rule L for `performance.summary`: exact values from a fixed set of runs (Q-9), a null tile where a
 * measurement is impossible, an empty answer on an empty store, and the access rules.
 *
 * The numbers below are hand-computed from the rows the test inserts, so the arithmetic of the endpoint is
 * pinned: two 10 SOL runs finishing at 11 SOL and 9.5 SOL, four of eleven orders filled, one delay of 0 ms and
 * one of 500 ms.
 */
final class PerformanceSummaryLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => Role::Analyst->value]);
    }

    /** @param array<string,mixed> $over */
    private function completedRun(User $by, string $finalCash, array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert(array_merge([
            'id' => $id,
            'mode' => 'historical_replay',
            'status' => 'completed',
            'environment' => 'paper',
            'dataset_ref' => 'data/local/datasets/x.jsonl',
            'config' => json_encode([
                'strategy' => ['kind' => 'mirror_wallet', 'wallet_id' => 'wallet:a', 'order_size_quote' => '1'],
                'latency' => ['added_delay_us' => 0],
                'start_cash_quote' => '10000000000',
            ]),
            'summary' => json_encode([
                'counters' => ['filled' => 2, 'rejected' => 3],
                'final_cash_quote' => $finalCash,
                'events_total' => 10,
                'orders_total' => 5,
                'open_positions' => 0,
            ]),
            'result_hash' => str_repeat('a', 64),
            'requested_by' => $by->id,
            'correlation_id' => (string) Str::uuid(),
            'finished_at' => now()->subHour(),
        ], $over));

        return $id;
    }

    public function test_tiles_come_from_the_runs_of_the_window(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '11000000000');
        $this->completedRun($analyst, '9500000000', [
            'config' => json_encode([
                'strategy' => ['kind' => 'mirror_wallet', 'wallet_id' => 'wallet:a', 'order_size_quote' => '1'],
                'latency' => ['added_delay_us' => 500_000],
                'start_cash_quote' => '10000000000',
            ]),
            // 2 filled of 6 orders: the window total becomes 4 filled of 11.
            'summary' => json_encode([
                'counters' => ['filled' => 2, 'rejected' => 4],
                'final_cash_quote' => '9500000000',
                'events_total' => 10,
                'orders_total' => 6,
                'open_positions' => 0,
            ]),
        ]);

        Sanctum::actingAs($analyst);
        $body = $this->getJson('/api/v1/performance/summary')->assertOk()->json();

        $this->assertSame('live', $body['meta']['source']);
        $this->assertSame('performance.summary', $body['meta']['resource']);

        $tiles = collect($body['data']['tiles'])->keyBy('label');
        $this->assertSame('0.500000000', $tiles['Paper net P&L 7d']['value'], '(+1.0) + (-0.5) SOL');
        $this->assertSame('36.4', $tiles['Fill rate']['value'], '4 of 11 orders');
        $this->assertSame('250', $tiles['Avg added latency']['value'], '(0 + 500) / 2 ms');
        $this->assertSame('2', $tiles['Runs in window']['value']);
        $this->assertNull($tiles['Break-even budget']['value'], 'Budget Lab is phase 4; never invented');
        $this->assertSame('unknown', $tiles['Break-even budget']['state']);
    }

    public function test_an_empty_store_answers_zero_runs_and_null_values(): void
    {
        Sanctum::actingAs($this->user());

        $body = $this->getJson('/api/v1/performance/summary')->assertOk()->json();
        $tiles = collect($body['data']['tiles'])->keyBy('label');

        $this->assertSame('0', $tiles['Runs in window']['value']);
        $this->assertNull($tiles['Paper net P&L 7d']['value'], 'no runs is not 0 P&L');
        $this->assertNull($tiles['Fill rate']['value']);
        $this->assertNull($tiles['Max drawdown']['value']);
        $this->assertSame('unknown', $tiles['Paper net P&L 7d']['state']);
        $this->assertSame('synthetic', $body['meta']['origin']);
    }

    public function test_a_run_older_than_the_window_is_not_counted(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '11000000000', ['finished_at' => now()->subDays(9)]);

        Sanctum::actingAs($analyst);
        $tiles = collect($this->getJson('/api/v1/performance/summary')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('0', $tiles['Runs in window']['value']);
    }

    public function test_a_run_that_lost_money_makes_the_tile_warn(): void
    {
        $analyst = $this->user();
        $this->completedRun($analyst, '9600000000');

        Sanctum::actingAs($analyst);
        $tiles = collect($this->getJson('/api/v1/performance/summary')->assertOk()->json('data.tiles'))->keyBy('label');

        $this->assertSame('-0.400000000', $tiles['Paper net P&L 7d']['value']);
        $this->assertSame('warn', $tiles['Paper net P&L 7d']['state']);
    }

    public function test_a_viewer_may_read_the_summary(): void
    {
        // `simulations.view` is the viewer's gate: the widget is readable read-only data, not an operation.
        Sanctum::actingAs(User::factory()->create(['role' => Role::Viewer->value]));

        $this->getJson('/api/v1/performance/summary')->assertOk();
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/performance/summary')->assertUnauthorized();
    }
}
