<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ui\Handlers\HeartbeatRecorder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Task W-006: every Laravel process reports its own liveness into `service_heartbeats`.
 *
 * The scheduler container runs this every 10 s for `web`, `scheduler` and `horizon` (whichever process
 * the container really hosts runs the tick itself); the long-running bus commands call the recorder
 * from their own loop. A service must never be shown "ok" without a fresh heartbeat.
 */
final class HeartbeatTickCommand extends Command
{
    protected $signature = 'heartbeat:tick {service : web|bus-relay|bus-consumer|scheduler|horizon} {--status=ok}';

    protected $description = 'Write one heartbeat row for this process';

    public function handle(HeartbeatRecorder $recorder): int
    {
        $service = (string) $this->argument('service');

        try {
            $recorder->record([
                'service' => $service,
                'instance' => gethostname() ?: 'container',
                'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'dev',
                'status' => (string) $this->option('status'),
                'at_us' => (int) (microtime(true) * 1_000_000),
                'details' => null,
            ]);
        } catch (Throwable $e) {
            $this->error('heartbeat failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
