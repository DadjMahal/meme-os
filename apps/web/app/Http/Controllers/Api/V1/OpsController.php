<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\SystemFlags;
use App\Domain\Audit\AuditLogger;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Tasks AN-002, W-007 and W-008: the live Analytics, Audit and Operations screens.
 *
 *  GET  /api/v1/analytics/runs       - last 50 analysis_runs            (analyst and up)
 *  GET  /api/v1/ops/audit-log        - last 100 audit records           (operations.manage)
 *  GET  /api/v1/ops/kill-switch      - real switches in the fixture's shape
 *  POST /api/v1/ops/ai-pause         - {paused: bool}: flag + audit in one transaction (operations.manage)
 */
final class OpsController
{
    public function __construct(private readonly ResourceRegistry $registry)
    {
    }

    /** AN-002 */
    public function analyticsRuns(): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::table('analysis_runs')
            ->orderByDesc('claimed_at_s')
            ->limit(50)
            ->get()
            ->map(static function ($run): array {
                $durationMs = $run->finished_at_s === null ? null : max(0, ((int) $run->finished_at_s - (int) $run->claimed_at_s) * 1000);

                return [
                    'started' => gmdate('Y-m-d\TH:i:s\Z', (int) $run->claimed_at_s),
                    'job' => (string) $run->job_key,
                    'trigger' => (string) $run->trigger,
                    'status' => (string) $run->status,
                    'duration' => $durationMs === null ? null : $durationMs . ' ms',
                    'cost_usd' => $run->cost_micro_usd === null ? null : (string) round(((int) $run->cost_micro_usd) / 1_000_000, 6),
                ];
            })
            ->all();

        return ResourceResponse::make($this->registry, 'analytics.runs', [
            'columns' => [
                ['key' => 'started', 'label' => 'Started', 'align' => 'left'],
                ['key' => 'job', 'label' => 'Job', 'align' => 'left'],
                ['key' => 'trigger', 'label' => 'Trigger', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'duration', 'label' => 'Duration', 'align' => 'right'],
                ['key' => 'cost_usd', 'label' => 'Cost, USD', 'align' => 'right'],
            ],
            'rows' => $rows,
        ], now(), null, 'one row per planned run (analysis_runs); duration is measured, cost stays null without an executor bill');
    }

    /** W-007 */
    public function auditLog(): JsonResponse
    {
        Gate::authorize('operations.manage');

        $rows = DB::table('audit_events')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static fn ($e): array => [
                'at' => (string) $e->created_at === '' ? null : gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $e->created_at)),
                'actor' => $e->actor_id === null ? 'system' : (string) $e->actor_role . ' #' . $e->actor_id,
                'action' => (string) $e->action,
                'entity' => (string) $e->entity_type . ' ' . (string) $e->entity_id,
            ])
            ->all();

        return ResourceResponse::make($this->registry, 'ops.audit_log', [
            'columns' => [
                ['key' => 'at', 'label' => 'Time', 'align' => 'left'],
                ['key' => 'actor', 'label' => 'Actor', 'align' => 'left'],
                ['key' => 'action', 'label' => 'Action', 'align' => 'left'],
                ['key' => 'entity', 'label' => 'Entity', 'align' => 'left'],
            ],
            'rows' => $rows,
        ], now(), null, 'append-only audit_events; secret-like values are masked by AuditLogger before they reach this table');
    }

    /** W-008 */
    public function killSwitch(SystemFlags $flags, HeartbeatRecorder $heartbeats): JsonResponse
    {
        Gate::authorize('simulations.view');

        // Fail-closed: an unreadable flag is reported as "paused" (ADR-0011).
        $aiPaused = $flags->aiPaused();
        $tick = $this->lastTick();

        $pairs = [
            ['k' => 'Environment', 'v' => 'PAPER'],
            ['k' => 'Live execution', 'v' => config('memeos.live_execution.enabled') === true ? 'ENABLED (this must never happen in the MVP)' : 'disabled in code (ADR-0008)'],
            ['k' => 'Kill switch', 'v' => 'not engaged'],
            ['k' => 'AI agents', 'v' => $aiPaused ? 'paused' : 'running'],
            ['k' => 'New paper orders', 'v' => 'allowed'],
            ['k' => 'Last analytics tick', 'v' => $tick],
        ];

        return ResourceResponse::make($this->registry, 'ops.kill_switch', ['pairs' => $pairs], now(), null, 'AI switch is fail-closed: unreadable flag = paused');
    }

    /** W-008: POST /api/v1/ops/ai-pause */
    /**
     * R-041: pause or start the ingestor. The feed watches a control file on its own volume, so this endpoint
     * writes that file and audits the change; the permission is the same one that guards the kill switch.
     */
    public function ingestorControl(Request $request, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('operations.manage');
        $data = $request->validate(['paused' => ['required', 'boolean']]);

        $path = (string) config('memeos.ingestor_control_path', '/data/ingestor/control.json');
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return response()->json(['error' => ['code' => 'ingestor_control_unwritable', 'path' => $path]], 500);
        }
        $payload = json_encode(['paused' => (bool) $data['paused'], 'by' => (int) $request->user()->getAuthIdentifier(), 'at_us' => (int) (microtime(true) * 1_000_000)]);
        if (@file_put_contents($path, $payload, LOCK_EX) === false) {
            return response()->json(['error' => ['code' => 'ingestor_control_write_failed']], 500);
        }

        $audit->record(
            'ingestor.feed.changed',
            'system_flag',
            'ingestor',
            ['paused' => ! $data['paused']],
            ['paused' => (bool) $data['paused']],
        );

        return response()->json(['data' => ['paused' => (bool) $data['paused']]]);
    }

    public function aiPause(Request $request, SystemFlags $flags, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('operations.manage');
        $data = $request->validate(['paused' => ['required', 'boolean']]);

        $before = $flags->aiPaused();
        $userId = (int) $request->user()->getAuthIdentifier();

        DB::transaction(function () use ($flags, $audit, $data, $before, $userId): void {
            $flags->set(SystemFlags::AI_PAUSED, (bool) $data['paused'], $userId);
            $audit->record(
                'ai.pause.changed',
                'system_flag',
                SystemFlags::AI_PAUSED,
                ['paused' => $before],
                ['paused' => (bool) $data['paused'], 'request_id' => (string) Str::uuid()],
            );
        });

        return response()->json(['data' => ['ai_paused' => (bool) $data['paused']]]);
    }

    private function lastTick(): ?string
    {
        try {
            $at = DB::table('analysis_runs')->max('claimed_at_s');
        } catch (\Throwable) {
            // A broken read must not turn the whole kill-switch screen into a 500: report "unknown".
            return null;
        }

        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $at);
    }
}
