<?php

declare(strict_types=1);

namespace App\Domain\Simulations\Handlers;

use Illuminate\Support\Facades\DB;

/**
 * Task W-005: `sim.evt.v1.<run_id>.<status>` from sim-runner, applied to `simulation_runs`.
 *
 * Rules (BACKLOG W-005):
 *  - the status only moves forward: queued -> accepted -> running -> completed | failed. A late
 *    `accepted` never pulls a finished run back;
 *  - `completed` stores result_hash, engine/fill-model versions, config_fingerprint, summary, finished_at;
 *  - `failed` stores the error code and message;
 *  - numbers are copied from the engine, never recomputed here (AGENTS.md P-5 / spec 13.1).
 */
final class SimEventHandler
{
    /** Forward-only ladder; `progress` keeps the current rung. */
    private const ORDER = [
        'queued' => 0,
        'accepted' => 1,
        'running' => 2,
        'completed' => 3,
        'failed' => 3,
        'cancelled' => 3,
    ];

    /**
     * @param array<string,mixed> $payload sim_event payload (already schema-checked)
     * @return string 'applied' | 'ignored_forward_only' | 'unknown_run'
     */
    public function handle(array $payload): string
    {
        $runId = (string) $payload['run_id'];
        $status = (string) $payload['status'];

        return DB::transaction(function () use ($runId, $status, $payload): string {
            $run = DB::table('simulation_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null) {
                return 'unknown_run';
            }

            $current = (string) $run->status;
            if (($current === 'completed' || $current === 'failed' || $current === 'cancelled') && $status !== $current) {
                return 'ignored_forward_only';
            }
            if ($status !== 'progress' && (self::ORDER[$status] ?? -1) < (self::ORDER[$current] ?? -1)) {
                return 'ignored_forward_only';
            }

            $update = ['updated_at' => now()];

            if ($status === 'progress') {
                $update['status'] = $current === 'accepted' ? 'running' : $current;
                $update['summary'] = json_encode([
                    'progress' => $payload['progress'],
                ], JSON_THROW_ON_ERROR);
            } else {
                $update['status'] = $status;
            }

            if ($status === 'accepted') {
                $update['started_at'] = now();
                $update['engine_version'] = $payload['engine_version'] ?? null;
                $update['fill_model_version'] = $payload['fill_model_version'] ?? null;
            }

            if ($status === 'completed') {
                $update['engine_version'] = $payload['engine_version'] ?? null;
                $update['fill_model_version'] = $payload['fill_model_version'] ?? null;
                $update['config_fingerprint'] = $payload['config_fingerprint'] ?? null;
                $update['result_hash'] = $payload['result_hash'] ?? null;
                $update['summary'] = $payload['summary'] === null ? null : json_encode($payload['summary'], JSON_THROW_ON_ERROR);
                $update['finished_at'] = now();
            }

            if ($status === 'failed') {
                $update['summary'] = json_encode([
                    'error' => $payload['error'],
                ], JSON_THROW_ON_ERROR);
                $update['finished_at'] = now();
            }

            DB::table('simulation_runs')->where('id', $runId)->update($update);

            return 'applied';
        });
    }
}
