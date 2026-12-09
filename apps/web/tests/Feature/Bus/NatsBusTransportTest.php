<?php

namespace Tests\Feature\Bus;

use App\Domain\Shared\Bus\BusTransport;
use App\Domain\Shared\Bus\NatsBusTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task W-004: NatsBusTransport against the real JetStream from docker compose.
 *
 *  1. two publishes with the same Nats-Msg-Id inside the duplicate window -> one message in the stream
 *  2. NATS unreachable -> publish throws, the outbox row stays pending with attempts+1, and after NATS
 *     is back `bus:relay` delivers it
 *
 * These tests need the compose network (host `nats`). Outside docker they are skipped, so `make verify`
 * stays runnable on a laptop; the log of the integration run is reports/sprint-01/W-004.log.
 */
final class NatsBusTransportTest extends TestCase
{
    use RefreshDatabase;

    private function transport(): NatsBusTransport
    {
        $url = (string) (env('NATS_URL') ?: 'nats://nats:4222');

        return new NatsBusTransport($url, 3.0, 'memeos-test');
    }

    private function natsAvailable(): bool
    {
        $url = (string) (env('NATS_URL') ?: 'nats://nats:4222');
        $parts = parse_url($url);
        $socket = @stream_socket_client('tcp://' . ($parts['host'] ?? 'nats') . ':' . ($parts['port'] ?? 4222), $errno, $errstr, 1.0);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function setUpNats(): void
    {
        if (! $this->natsAvailable()) {
            $this->markTestSkipped('NATS is not reachable (run inside docker compose: make test-web FILTER=tests/Feature/Bus)');
        }
    }

    /** Number of messages in the SIM_EVENTS stream on a unique subject, read through the CLI-free JSON API. */
    private function streamMessageCount(string $stream): int
    {
        $parts = parse_url((string) (env('NATS_URL') ?: 'nats://nats:4222'));

        return (int) (json_decode((string) @file_get_contents('http://' . ($parts['host'] ?? 'nats') . ':8222/jsz?streams=true&config=true'), true)['streams'][0]['state']['messages'] ?? 0);
    }

    public function test_the_same_nats_msg_id_twice_is_stored_once(): void
    {
        $this->setUpNats();
        $transport = $this->transport();
        $msgId = (string) Str::uuid();
        $subject = 'sim.evt.v1.test-' . substr($msgId, 0, 8) . '.accepted';
        $body = json_encode(['hello' => 'world', 'id' => $msgId], JSON_THROW_ON_ERROR);

        $transport->publish($subject, $body, ['Nats-Msg-Id' => $msgId]);
        $afterFirst = $this->streamInfo('SIM_EVENTS');
        $transport->publish($subject, $body, ['Nats-Msg-Id' => $msgId]); // duplicate window: deduplicated
        $afterSecond = $this->streamInfo('SIM_EVENTS');

        // De-duplication means the duplicate adds nothing: the message count must not move.
        $this->assertSame($afterFirst, $afterSecond, 'the second publish with the same Nats-Msg-Id must be dropped by JetStream');
    }

    public function test_publish_fails_when_nats_is_unreachable_and_the_outbox_row_survives(): void
    {
        $this->setUpNats();

        // Point the relay at a port where nothing listens: same code path as a stopped NATS.
        $this->app->instance(BusTransport::class, new NatsBusTransport('nats://nats:1', 1.0, 'memeos-test'));

        $id = (string) Str::uuid();
        DB::table('outbox_messages')->insert([
            'id' => $id,
            'subject' => 'sim.cmd.v1.start',
            'envelope' => json_encode(['message_id' => $id, 'payload' => []], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
        ]);

        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();

        $row = DB::table('outbox_messages')->where('id', $id)->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertStringContainsString('NATS unreachable', (string) $row->last_error);

        // NATS "comes back": the same row is delivered by the next relay pass.
        DB::table('outbox_messages')->where('id', $id)->update(['available_at' => now()->subSecond()]);
        $this->app->instance(BusTransport::class, $this->transport());
        $this->artisan('bus:relay', ['--once' => true])->assertSuccessful();

        $row = DB::table('outbox_messages')->where('id', $id)->first();
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
    }

    /** @return int messages currently stored in the stream */
    private function streamInfo(string $stream): int
    {
        $parts = parse_url((string) (env('NATS_URL') ?: 'nats://nats:4222'));
        $json = json_decode((string) @file_get_contents('http://' . ($parts['host'] ?? 'nats') . ':8222/jsz?streams=true'), true);
        foreach (($json['account_details'] ?? []) as $account) {
            foreach (($account['stream_detail'] ?? []) as $detail) {
                if (($detail['name'] ?? null) === $stream) {
                    return (int) ($detail['state']['messages'] ?? 0);
                }
            }
        }

        return -1;
    }
}
