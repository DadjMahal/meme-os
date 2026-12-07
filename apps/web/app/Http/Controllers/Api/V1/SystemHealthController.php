<?php

declare(strict_types=1);


namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** GET /api/v1/system/health (spec 17.2). A component that cannot be checked is "unknown", never "ok". */
final class SystemHealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->probe(static fn () => DB::select('select 1')),
            'redis' => $this->probe(static fn () => Redis::connection()->ping()),
            'outbox_backlog' => $this->value(static fn () => DB::table('outbox_messages')->where('status', 'pending')->count()),
            'outbox_failed' => $this->value(static fn () => DB::table('outbox_messages')->where('status', 'failed')->count()),
            // Filled from sys.health.v1.* heartbeats - task W-006.
            'nats' => 'unknown',
            'ingestor' => 'unknown',
            'sim_runner' => 'unknown',
            'research_worker' => 'unknown',
        ];

        return response()->json([
            'data' => [
                'live_execution_enabled' => (bool) config('memeos.live_execution.enabled'),
                'checks' => $checks,
            ],
        ]);
    }

    private function probe(callable $fn): string
    {
        try {
            $fn();

            return 'ok';
        } catch (Throwable) {
            return 'down';
        }
    }

    private function value(callable $fn): int|string
    {
        try {
            return (int) $fn();
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
