<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D-011, rule L for `market.new_pools`: a fixed set of rows gives exact expected values (Q-9), an empty store
 * answers an empty table, the origin comes from the rows that were read (ADR-0016) and a pool keeps the
 * liquidity it was opened with instead of the liquidity it has now.
 */
final class MarketNewPoolsLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => 'analyst']);
    }

    /** @param array<string,mixed> $overrides */
    private function event(string $id, string $pool, string $type, string $observedAt, array $overrides = []): void
    {
        DB::table('market_events')->insert(array_merge([
            'event_id' => str_pad(substr($id, 0, 60), 64, 'x'),
            'source_id' => 'synthetic:demo:1',
            'source_event_id' => $id,
            'revision' => 0,
            'event_type' => $type,
            'finality' => 'finalized',
            'chain_id' => 'synthetic-1',
            'event_time' => $observedAt,
            'observed_at' => $observedAt,
            'processed_at' => $observedAt,
            'asset_ref' => 'token:' . str_replace('pool:', '', $pool),
            'pool_ref' => $pool,
            'quality_flags' => '[]',
        ], $overrides));
    }

    public function test_the_table_shows_the_newest_pool_first_with_its_opening_liquidity(): void
    {
        Sanctum::actingAs($this->user());

        // Older pool: opened with 100 SOL, later grew to 900 SOL. The table must show 100.
        $this->event('a1', 'pool:alpha', 'pool_snapshot', '2026-12-01 10:00:00Z', [
            'reserve_quote' => 100_000_000_000,
            'pool_fee_bps' => 30,
        ]);
        $this->event('a2', 'pool:alpha', 'pool_snapshot', '2026-12-01 11:00:00Z', [
            'reserve_quote' => 900_000_000_000,
            'pool_fee_bps' => 30,
        ]);

        // Newer pool.
        $this->event('b1', 'pool:beta', 'pool_snapshot', '2026-12-02 09:00:00Z', [
            'reserve_quote' => 2_500_000_000,
            'pool_fee_bps' => 100,
        ]);

        $rows = $this->getJson('/api/v1/market/pools/new')->assertOk()->json('data.rows');

        $this->assertCount(2, $rows);
        $this->assertSame('pool:beta', $rows[0]['pool_id'], 'newest pool first');
        $this->assertSame('BETA/SOL', $rows[0]['pair']);
        $this->assertSame('cpmm', $rows[0]['model']);
        $this->assertSame('2.5', $rows[0]['liquidity_sol']);
        $this->assertSame('100', $rows[0]['fee_bps']);
        $this->assertSame('2026-12-02T09:00:00Z', $rows[0]['created_at']);

        $this->assertSame('pool:alpha', $rows[1]['pool_id']);
        $this->assertSame('100', $rows[1]['liquidity_sol'], 'the pool keeps the liquidity it was opened with');
        $this->assertSame('30', $rows[1]['fee_bps']);
    }

    public function test_an_empty_store_answers_an_empty_table(): void
    {
        Sanctum::actingAs($this->user());

        $response = $this->getJson('/api/v1/market/pools/new')->assertOk();

        $this->assertSame([], $response->json('data.rows'));
        $this->assertNotEmpty($response->json('data.columns'), 'the table keeps its columns without rows');
        $this->assertSame('real', $response->json('meta.origin'));
    }

    public function test_the_origin_is_synthetic_when_the_rows_are(): void
    {
        Sanctum::actingAs($this->user());
        $this->event('c1', 'pool:gamma', 'pool_snapshot', '2026-12-03 09:00:00Z', ['reserve_quote' => 1_000_000_000]);

        $this->assertSame('synthetic', $this->getJson('/api/v1/market/pools/new')->json('meta.origin'));
    }

    public function test_the_resource_is_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        $this->assertSame('live', $contract['resources']['market.new_pools']['status']);
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/market/pools/new')->assertUnauthorized();
    }
}
