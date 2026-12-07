<?php

namespace Tests\Feature\Bus;

use App\Domain\Shared\Bus\BusTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Task W-002, item 6: `bus:relay --once` over the outbox (ADR-0004).
 *
 * pending -> sent with a working transport; a failing transport bumps attempts, postpones the row and
 * finally marks it `failed` once max_attempts is reached.
 */
final class OutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string,mixed> $overrides */
    private function pendingMessage(array $overrides = []): string
    {
        $id = (string) Str::uuid();
        DB::table('outbox_messages')->insert([
            'id' => $id,
            'subject' => 'sim.cmd.v1.start',
            'envelope' => json_encode([
                'message_id' => $id,
                'message_type' => 'sim.cmd.v1.start',
                'schema_version' => 1,
                'correlation_id' => (string) Str::uuid(),
                'causation_id' => null,
                'idempotency_key' => 'test:' . $id,
                'deadline_us' => (int) (microtime(true) * 1_000_000) + 3_600_000_000,
                'produced_at_us' => (int) (microtime(true) * 1_000_000),
                'producer' => 'web',
                'audit' => ['actor_id' => null, 'actor_role' => null, 'request_id' => null],
                'payload' => ['run_id' => $id, 'mode' => 'historical_replay', 'config' => []],
            ], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
            ...$overrides,
        ]);

        return $id;
    }

    public function test_pending_message_becomes_sent_with_the_log_transport(): void
    {
        $id = $this->pendingMessage();

        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();

        $row = DB::table('outbox_messages')->where('id', $id)->first();
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
        $this->assertSame(0, (int) $row->attempts);
    }

    public function test_a_failing_transport_retries_with_backoff_and_then_marks_the_row_failed(): void
    {
        // The relay resolves BusTransport from the container, so a broken broker is one binding.
        $this->app->instance(BusTransport::class, new class implements BusTransport
        {
            public function publish(string $subject, string $body, array $headers): void
            {
                throw new RuntimeException('bus is down (simulated)');
            }
        });

        $id = $this->pendingMessage();

        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();

        $row = DB::table('outbox_messages')->where('id', $id)->first();
        $this->assertSame('pending', $row->status, 'a retryable row stays pending');
        $this->assertSame(1, (int) $row->attempts);
        $this->assertStringContainsString('bus is down', (string) $row->last_error);
        $this->assertTrue(
            strtotime((string) $row->available_at) > time(),
            'the row must be postponed (exponential backoff), not retried immediately'
        );

        // Backoff gate: the row is not due yet, so this pass publishes nothing.
        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();
        $this->assertSame(1, (int) DB::table('outbox_messages')->where('id', $id)->value('attempts'));

        // Last attempt: max_attempts reached -> failed, and it never leaves the pending set again.
        config(['memeos.bus.max_attempts' => 2]);
        DB::table('outbox_messages')->where('id', $id)->update(['available_at' => now()->subSecond()]);

        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();

        $row = DB::table('outbox_messages')->where('id', $id)->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame(2, (int) $row->attempts);
    }
}
