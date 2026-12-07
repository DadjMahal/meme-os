<?php

declare(strict_types=1);

namespace App\Domain\Ui\Handlers;

use Illuminate\Support\Facades\DB;

/**
 * Task W-005 / W-006: record a heartbeat (no envelope, newest wins per service+instance).
 *
 * The reader rule lives in contracts/events/v1/heartbeat.schema.json: never seen -> unknown,
 * older than 30 s -> down, otherwise the reported status. A service is never shown "ok" without
 * a fresh heartbeat.
 */
final class HeartbeatRecorder
{
    public const STALE_AFTER_S = 30;

    /** @param array<string,mixed> $payload heartbeat payload */
    public function record(array $payload): void
    {
        DB::table('service_heartbeats')->upsert(
            [[
                'service' => (string) $payload['service'],
                'instance' => (string) $payload['instance'],
                'version' => (string) $payload['version'],
                'status' => (string) $payload['status'],
                'at_us' => (int) $payload['at_us'],
                'details' => isset($payload['details']) && $payload['details'] !== null
                    ? json_encode($payload['details'], JSON_THROW_ON_ERROR)
                    : null,
                'received_at' => now(),
            ]],
            ['service', 'instance'],
            ['version', 'status', 'at_us', 'details', 'received_at'],
        );
    }

    /**
     * Status of a service as the API must report it.
     *
     * @return array{status:string,last_seen_s:float|null,instance:string|null,version:string|null,details:mixed}
     */
    public function status(string $service, ?int $nowUs = null): array
    {
        $nowUs ??= (int) (microtime(true) * 1_000_000);
        $rows = DB::table('service_heartbeats')->where('service', $service)->orderByDesc('at_us')->get();
        if ($rows->isEmpty()) {
            return ['status' => 'unknown', 'last_seen_s' => null, 'instance' => null, 'version' => null, 'details' => null];
        }

        $newest = $rows->first();
        $ageS = max(0.0, ($nowUs - (int) $newest->at_us) / 1_000_000);
        $status = $ageS > self::STALE_AFTER_S ? 'down' : (string) $newest->status;

        return [
            'status' => $status,
            'last_seen_s' => round($ageS, 1),
            'instance' => (string) $newest->instance,
            'version' => (string) $newest->version,
            'details' => $newest->details === null ? null : json_decode((string) $newest->details, true),
        ];
    }
}
