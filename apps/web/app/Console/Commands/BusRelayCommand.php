<?php

declare(strict_types=1);


namespace App\Console\Commands;

use App\Domain\Shared\Bus\BusTransport;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Outbox relay: outbox_messages -> NATS JetStream (ADR-0004). Runs as its own container.
 * Safe to run several instances (FOR UPDATE SKIP LOCKED). Delivery is at-least-once; the broker
 * de-duplicates on Nats-Msg-Id and consumers on idempotency_key.
 */
final class BusRelayCommand extends Command
{
    protected $signature = 'bus:relay {--once : Process one batch and exit} {--batch=100} {--sleep-ms=250}';

    protected $description = 'Publish pending outbox messages to the event bus';

    public function handle(BusTransport $transport): int
    {
        $batch = max(1, (int) $this->option('batch'));
        $maxAttempts = (int) config('memeos.bus.max_attempts', 10);

        do {
            // Task W-006: this process reports its own liveness; the reader treats >30 s as down.
            $this->heartbeat();

            $processed = DB::transaction(function () use ($transport, $batch, $maxAttempts): int {
                $rows = DB::table('outbox_messages')
                    ->where('status', 'pending')
                    ->where('available_at', '<=', now())
                    ->orderBy('created_at')
                    ->limit($batch)
                    ->lock('for update skip locked')
                    ->get();

                foreach ($rows as $row) {
                    try {
                        $transport->publish($row->subject, (string) $row->envelope, ['Nats-Msg-Id' => $row->id]);
                        DB::table('outbox_messages')->where('id', $row->id)->update(['status' => 'sent', 'sent_at' => now()]);
                    } catch (Throwable $e) {
                        $attempts = $row->attempts + 1;
                        DB::table('outbox_messages')->where('id', $row->id)->update([
                            'attempts' => $attempts,
                            'status' => $attempts >= $maxAttempts ? 'failed' : 'pending',
                            // exponential backoff, capped at 5 minutes
                            'available_at' => now()->addSeconds(min(300, 2 ** $attempts)),
                            'last_error' => mb_substr($e->getMessage(), 0, 500),
                        ]);
                    }
                }

                return $rows->count();
            });

            if ($this->option('once')) {
                break;
            }
            if ($processed === 0) {
                usleep(max(10, (int) $this->option('sleep-ms')) * 1000);
            }
        } while (true);

        return self::SUCCESS;
    }

    private function heartbeat(): void
    {
        try {
            app(HeartbeatRecorder::class)->record([
                'service' => 'bus-relay',
                'instance' => gethostname() ?: 'container',
                'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'dev',
                'status' => 'ok',
                'at_us' => (int) (microtime(true) * 1_000_000),
                'details' => null,
            ]);
        } catch (Throwable) {
            // A heartbeat must never stop the relay.
        }
    }
}
