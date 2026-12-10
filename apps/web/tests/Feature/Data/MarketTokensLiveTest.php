<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * W-020, rule L for `market.tokens`: a fixed set of rows gives exact values (Q-9), an empty store answers an
 * empty table, `safety` stays null because no scorer exists yet, and the 1h volume window follows the feed clock.
 */
final class MarketTokensLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => 'analyst']);
    }

    /** @param array<string,mixed> $overrides */
    private function event(string $id, string $token, string $type, string $observedAt, array $overrides = []): void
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
            'asset_ref' => $token,
            'pool_ref' => 'pool:' . str_replace('token:', '', $token),
            'quality_flags' => '[]',
        ], $overrides));
    }

    public function test_a_row_carries_liquidity_volume_holders_and_a_null_safety_score(): void
    {
        Sanctum::actingAs($this->user());

        // First appearance, opening snapshot, a swap inside the last hour and one outside it.
        $this->event('t1', 'token:sol', 'pool_snapshot', '2026-12-01 08:00:00Z', ['reserve_quote' => 50_000_000_000]);
        $this->event('t2', 'token:sol', 'pool_snapshot', '2026-12-01 10:00:00Z', ['reserve_quote' => 250_000_000_000]);
        $this->event('t3', 'token:sol', 'swap', '2026-12-01 09:40:00Z', ['quote_amount' => 1_000_000_000, 'wallet_ref' => 'wallet:a']);
        $this->event('t4', 'token:sol', 'swap', '2026-12-01 07:00:00Z', ['quote_amount' => 9_000_000_000, 'wallet_ref' => 'wallet:b']);

        $row = $this->getJson('/api/v1/market/tokens')->assertOk()->json('data.rows.0');

        $this->assertSame('token:sol', $row['token_id']);
        $this->assertSame('SOL', $row['symbol']);
        $this->assertSame('250', $row['liquidity_sol'], 'newest snapshot wins');
        $this->assertSame('1', $row['volume_1h_sol'], 'only the swap inside the last hour counts');
        $this->assertSame('2', $row['holders']);
        $this->assertNull($row['safety'], 'no scorer exists yet, so no number');
        $this->assertSame('watch', $row['state']);
    }

    public function test_a_token_seen_within_the_last_hour_of_the_feed_is_new(): void
    {
        Sanctum::actingAs($this->user());

        $this->event('o1', 'token:old', 'pool_snapshot', '2026-12-01 08:00:00Z', ['reserve_quote' => 1_000_000_000]);
        $this->event('n1', 'token:new', 'pool_snapshot', '2026-12-01 10:00:00Z', ['reserve_quote' => 1_000_000_000]);

        $rows = $this->getJson('/api/v1/market/tokens')->assertOk()->json('data.rows');

        $this->assertSame('token:new', $rows[0]['token_id'], 'newest token first');
        $this->assertSame('new', $rows[0]['state'], '0 minutes old at the feed clock');
        $this->assertSame('watch', $rows[1]['state']);
        $this->assertSame('2 h', $rows[1]['age']);
    }

    public function test_an_empty_store_answers_an_empty_table(): void
    {
        Sanctum::actingAs($this->user());

        $response = $this->getJson('/api/v1/market/tokens')->assertOk();

        $this->assertSame([], $response->json('data.rows'));
        $this->assertNotEmpty($response->json('data.columns'));
        $this->assertNull($response->json('meta.as_of'));
        $this->assertSame('real', $response->json('meta.origin'));
    }

    public function test_the_origin_is_synthetic_when_the_rows_are(): void
    {
        Sanctum::actingAs($this->user());
        $this->event('s1', 'token:one', 'pool_snapshot', '2026-12-01 10:00:00Z', ['reserve_quote' => 1_000_000_000]);

        $this->assertSame('synthetic', $this->getJson('/api/v1/market/tokens')->json('meta.origin'));
    }

    public function test_the_resource_is_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        $this->assertSame('live', $contract['resources']['market.tokens']['status']);
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/market/tokens')->assertUnauthorized();
    }
}
