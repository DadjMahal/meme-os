<?php

declare(strict_types=1);

namespace Tests\Feature\Simulations;

use App\Domain\Simulations\DatasetSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S-030: a snapshot is a function of its selection, and a later event cannot change it.
 */
final class DatasetSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/memeos-snapshot-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/' . DatasetSnapshot::DIR . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root . '/' . DatasetSnapshot::DIR);
        @rmdir($this->root);
        parent::tearDown();
    }

    private function event(string $id, string $at, string $pool = 'pool:a'): void
    {
        DB::table('market_events')->insert([
            'event_id' => str_pad(substr($id, 0, 60), 64, 'x'),
            'source_id' => 'synthetic:demo:1',
            'source_event_id' => $id,
            'revision' => 0,
            'event_type' => 'swap',
            'finality' => 'finalized',
            'chain_id' => 'synthetic-1',
            'event_time' => $at,
            'observed_at' => $at,
            'processed_at' => $at,
            'asset_ref' => 'token:a',
            'pool_ref' => $pool,
            'wallet_ref' => 'wallet:a',
            'side' => 'buy',
            'quantity' => 1000,
            'quote_amount' => 1000,
            'quality_flags' => '[]',
        ]);
    }

    public function test_the_same_range_twice_produces_the_same_hash(): void
    {
        $this->event('a', '2026-12-01 10:00:00Z');
        $this->event('b', '2026-12-01 10:00:01Z');

        $first = DatasetSnapshot::build(null, null, 0, 2_000_000_000_000_000, $this->root);
        $second = DatasetSnapshot::build(null, null, 0, 2_000_000_000_000_000, $this->root);

        $this->assertSame($first->hash, $second->hash);
        $this->assertSame($first->ref, $second->ref);
        $this->assertSame(2, $first->events);
    }

    public function test_an_event_that_arrives_after_the_snapshot_does_not_change_it(): void
    {
        $twoDays = (int) (strtotime('2026-12-03 00:00:00 UTC') * 1_000_000);
        $this->event('a', '2026-12-01 10:00:00Z');
        $before = DatasetSnapshot::build(null, null, 0, $twoDays, $this->root);
        $body = file_get_contents($this->root . '/' . DatasetSnapshot::DIR . '/' . basename($before->ref));

        // A late event with a much later observation time: it is outside the frozen range.
        $this->event('late', '2026-12-05 10:00:00Z');
        $after = DatasetSnapshot::build(null, null, 0, $twoDays, $this->root);

        $this->assertSame($before->hash, $after->hash, 'the frozen window is unaffected by a later event');
        $this->assertSame($body, file_get_contents($this->root . '/' . DatasetSnapshot::DIR . '/' . basename($before->ref)), 'the file itself did not change');
    }

    public function test_the_selection_is_part_of_the_snapshot(): void
    {
        $this->event('a', '2026-12-01 10:00:00Z', 'pool:a');
        $this->event('b', '2026-12-01 10:00:01Z', 'pool:b');

        $onlyA = DatasetSnapshot::build(null, ['pool:a'], 0, 2_000_000_000_000_000, $this->root);
        $both = DatasetSnapshot::build(null, null, 0, 2_000_000_000_000_000, $this->root);

        $this->assertNotSame($onlyA->hash, $both->hash);
        $this->assertSame(1, $onlyA->events);
        $this->assertSame(2, $both->events);
    }

    public function test_an_empty_selection_is_refused(): void
    {
        $this->expectExceptionMessage('the selection is empty');

        DatasetSnapshot::build(null, null, 0, 2_000_000_000_000_000, $this->root);
    }

    public function test_the_range_is_half_open(): void
    {
        $this->event('a', '2026-12-01 10:00:00Z');
        $this->event('b', '2026-12-01 10:01:00Z');

        // 10:00:00 inclusive, 10:01:00 exclusive.
        $from = (int) (strtotime('2026-12-01 10:00:00 UTC') * 1_000_000);
        $to = (int) (strtotime('2026-12-01 10:01:00 UTC') * 1_000_000);
        $snapshot = DatasetSnapshot::build(null, null, $from, $to, $this->root);

        $this->assertSame(1, $snapshot->events);
    }
}
