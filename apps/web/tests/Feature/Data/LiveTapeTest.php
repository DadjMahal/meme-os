<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sprint 04 — W-211: the last two mocks become live. The tape is the newest canonical events we stored;
 * the pipeline counts what the analytics tables know. An empty database answers empty, never invented.
 */
final class LiveTapeTest extends TestCase
{
    use RefreshDatabase;

    private function analyst(): User
    {
        $user = User::factory()->create(['role' => 'analyst']);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_the_tape_lists_the_newest_stored_events(): void
    {
        $this->analyst();

        DB::table('market_events')->insert([
            'event_id' => 'e1',
            'source_id' => 'synthetic:demo:1',
            'source_event_id' => '1',
            'revision' => 1,
            'event_type' => 'swap',
            'finality' => 'final',
            'chain_id' => 'synthetic-1',
            'event_time' => now()->subMinutes(2),
            'observed_at' => now()->subMinutes(2),
            'processed_at' => now()->subMinutes(2),
            'asset_ref' => 'token:mooncat',
            'pool_ref' => 'pool:demo-1',
            'wallet_ref' => 'wallet:abc',
            'side' => 'buy',
            'quantity' => '812000000000',
            'quote_amount' => '812000000000',
            'quality_flags' => json_encode([]),
            'payload_ref' => null,
        ]);

        $response = $this->getJson('/api/v1/market/tape');
        $response->assertOk();
        $response->assertJsonPath('meta.resource', 'market.tape');
        $response->assertJsonPath('meta.source', 'live');
        $response->assertJsonCount(1, 'data.items');

        $item = $response->json('data.items.0');
        $this->assertSame(['at', 'title', 'body', 'severity', 'tag'], array_keys($item));
        $this->assertStringContainsString('MOONCAT', $item['title']);
        $this->assertSame('onchain', $item['tag']);
    }

    public function test_an_empty_store_gives_an_empty_tape_with_a_reason(): void
    {
        $this->analyst();

        $response = $this->getJson('/api/v1/market/tape');
        $response->assertOk();
        $response->assertJsonCount(0, 'data.items');
        $this->assertTrue($response->json('meta.stale'));
        $this->assertSame('no canonical events stored yet', $response->json('meta.notes'));
    }

    public function test_the_pipeline_counts_five_stages_from_the_analytics_tables(): void
    {
        $this->analyst();

        DB::table('market_events')->insert([
            'event_id' => 'p1',
            'source_id' => 'synthetic:demo:1',
            'source_event_id' => '1',
            'revision' => 1,
            'event_type' => 'pool_created',
            'finality' => 'final',
            'chain_id' => 'synthetic-1',
            'event_time' => now(),
            'observed_at' => now(),
            'processed_at' => now(),
            'asset_ref' => 'token:mooncat',
            'pool_ref' => 'pool:demo-1',
            'wallet_ref' => null,
            'side' => null,
            'quantity' => null,
            'quote_amount' => null,
            'quality_flags' => json_encode([]),
            'payload_ref' => null,
        ]);

        DB::table('an_scores')->insert([
            'subject_type' => 'token',
            'subject_id' => 'token:mooncat',
            'score' => 'safety',
            'value' => 55,
            'score_version' => 'baseline-v0',
            'computed_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/candidates/pipeline');
        $response->assertOk();
        $response->assertJsonPath('meta.resource', 'candidates.pipeline');
        $response->assertJsonPath('meta.source', 'live');

        $bars = $response->json('data.bars');
        $this->assertCount(5, $bars);
        $this->assertSame(['label', 'value', 'note'], array_keys($bars[0]));
        $this->assertSame('Detected', $bars[0]['label']);
        $this->assertSame(1, $bars[0]['value']);
        $this->assertSame(55 >= 40 ? 1 : 0, $bars[3]['value'], 'watchlist counts safety >= 40');
    }
}
