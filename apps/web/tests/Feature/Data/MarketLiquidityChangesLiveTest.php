<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D-012, rule L for `market.liquidity_changes`: the percentage is computed independently in the test (Q-9), an
 * empty store answers empty bars, a pool with a single snapshot is reported as "no comparison" rather than 0 %,
 * and the window is anchored to the newest snapshot in the store, not to the wall clock.
 */
final class MarketLiquidityChangesLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => 'analyst']);
    }

    private function snapshot(string $id, string $pool, string $observedAt, int $reserveQuote): void
    {
        DB::table('market_events')->insert([
            'event_id' => str_pad(substr($id, 0, 60), 64, 'x'),
            'source_id' => 'synthetic:demo:1',
            'source_event_id' => $id,
            'revision' => 0,
            'event_type' => 'pool_snapshot',
            'finality' => 'finalized',
            'chain_id' => 'synthetic-1',
            'event_time' => $observedAt,
            'observed_at' => $observedAt,
            'processed_at' => $observedAt,
            'asset_ref' => 'token:' . str_replace('pool:', '', $pool),
            'pool_ref' => $pool,
            'reserve_quote' => $reserveQuote,
            'pool_fee_bps' => 30,
            'quality_flags' => '[]',
        ]);
    }

    public function test_the_change_is_measured_against_the_snapshot_an_hour_before_the_newest(): void
    {
        Sanctum::actingAs($this->user());

        // alpha: 100 SOL two hours ago, 150 SOL now -> +50 %.
        $this->snapshot('a1', 'pool:alpha', '2026-12-01 08:00:00Z', 100_000_000_000);
        $this->snapshot('a2', 'pool:alpha', '2026-12-01 10:00:00Z', 150_000_000_000);

        // beta: 200 SOL two hours ago, 100 SOL now -> -50 %.
        $this->snapshot('b1', 'pool:beta', '2026-12-01 08:00:00Z', 200_000_000_000);
        $this->snapshot('b2', 'pool:beta', '2026-12-01 10:00:00Z', 100_000_000_000);

        // gamma: one snapshot only -> no comparison.
        $this->snapshot('c1', 'pool:gamma', '2026-12-01 10:00:00Z', 42_000_000_000);

        // A snapshot inside the last hour of alpha must not be used as the baseline.
        $this->snapshot('a3', 'pool:alpha', '2026-12-01 09:30:00Z', 999_000_000_000);

        $bars = $this->getJson('/api/v1/market/liquidity-changes')->assertOk()->json('data.bars');
        $byLabel = [];
        foreach ($bars as $bar) {
            $byLabel[$bar['label']] = $bar;
        }

        // assertEquals, not assertSame: JSON turns 50.0 into 50 and the contract only cares about the number.
        $this->assertEquals(50.0, $byLabel['ALPHA']['value'], '+50 % from 100 to 150 SOL');
        $this->assertEquals(-50.0, $byLabel['BETA']['value']);
        $this->assertNull($byLabel['GAMMA']['value'], 'a single snapshot is not a 0 % change');
        $this->assertSame('no snapshot an hour before the newest one', $byLabel['GAMMA']['note']);
        $this->assertEquals(50.0, $bars[0]['value'], 'the largest gain comes first');
    }

    public function test_an_empty_store_answers_empty_bars(): void
    {
        Sanctum::actingAs($this->user());

        $response = $this->getJson('/api/v1/market/liquidity-changes')->assertOk();

        $this->assertSame([], $response->json('data.bars'));
        $this->assertSame('pool', $response->json('data.x_label'));
        $this->assertSame('real', $response->json('meta.origin'));
    }

    public function test_the_origin_is_synthetic_when_the_rows_are(): void
    {
        Sanctum::actingAs($this->user());
        $this->snapshot('d1', 'pool:delta', '2026-12-01 10:00:00Z', 10_000_000_000);

        $this->assertSame('synthetic', $this->getJson('/api/v1/market/liquidity-changes')->json('meta.origin'));
    }

    public function test_the_resource_is_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        $this->assertSame('live', $contract['resources']['market.liquidity_changes']['status']);
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/market/liquidity-changes')->assertUnauthorized();
    }
}
