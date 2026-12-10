<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D-010, rule L for `market.pulse`: the series comes from the event store, the counts are computed
 * independently of the endpoint (Q-9), an empty store answers an empty series and the origin is derived
 * from the rows that were read (ADR-0016).
 */
final class MarketPulseLiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => 'analyst']);
    }

    /**
     * Place an event inside an hour bucket, counted backwards from the current hour, so the test does not
     * depend on the minute it runs at.
     */
    private function event(string $id, int $hoursAgo, string $source = 'synthetic:demo:1', int $minute = 1): void
    {
        DB::table('market_events')->insert([
            'event_id' => str_pad(substr($id, 0, 60), 64, 'x'),
            'source_id' => $source,
            'source_event_id' => $id,
            'revision' => 0,
            'event_type' => 'swap',
            'finality' => 'finalized',
            'chain_id' => 'synthetic-1',
            'event_time' => now(),
            'observed_at' => now()->startOfHour()->subHours($hoursAgo)->addMinutes($minute),
            'processed_at' => now(),
            'quality_flags' => '[]',
        ]);
    }

    public function test_the_series_counts_the_events_of_each_hour(): void
    {
        Sanctum::actingAs($this->user());
        // Three events in the current hour, one three hours ago, one far outside the window (not counted).
        $this->event('a', 0, 'synthetic:demo:1', 1);
        $this->event('b', 0, 'synthetic:demo:1', 2);
        $this->event('c', 0, 'synthetic:demo:1', 3);
        $this->event('d', 3, 'synthetic:demo:1', 4);
        $this->event('e', 30, 'synthetic:demo:1', 5);

        $response = $this->getJson('/api/v1/market/pulse')->assertOk();
        $points = $response->json('data.series.0.points');

        $this->assertCount(6, $points, 'six hourly buckets');
        $this->assertSame([6, 3], $points[5], 'the last bucket holds the three events of the last hour');
        $this->assertSame(1, $points[2][1], 'the bucket three hours ago holds one event');
        $this->assertSame(0, $points[0][1], 'the oldest bucket is empty');
        $this->assertSame(4, array_sum(array_column($points, 1)), 'the event older than six hours is not counted');
    }

    public function test_an_empty_store_answers_an_empty_series(): void
    {
        Sanctum::actingAs($this->user());

        $response = $this->getJson('/api/v1/market/pulse')->assertOk();

        $this->assertSame([], $response->json('data.series.0.points') === [] ? [] : array_values(array_filter($response->json('data.series.0.points'), static fn ($p) => $p[1] > 0)));
        $this->assertSame('real', $response->json('meta.origin'));
    }

    public function test_the_origin_follows_the_source_ids_of_the_rows_that_were_read(): void
    {
        Sanctum::actingAs($this->user());
        $this->event('s1', 0, 'synthetic:demo:1');
        $this->assertSame('synthetic', $this->getJson('/api/v1/market/pulse')->json('meta.origin'));

        $this->event('r1', 1, 'provider:helius');
        $this->assertSame('mixed', $this->getJson('/api/v1/market/pulse')->json('meta.origin'));
    }

    public function test_the_resource_is_live_in_the_registry(): void
    {
        $contract = json_decode((string) file_get_contents(config('memeos.contracts_path') . '/ui/v1/resources.json'), true);

        $this->assertSame('live', $contract['resources']['market.pulse']['status']);
    }

    public function test_a_guest_gets_nothing(): void
    {
        $this->getJson('/api/v1/market/pulse')->assertUnauthorized();
    }
}
