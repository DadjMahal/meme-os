<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\AnalyticsTick;
use App\Domain\Analytics\JobCatalog;
use App\Domain\Analytics\RunPlanner;
use App\Domain\Audit\AuditLogger;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class AnalyticsController
{
    /** GET /api/v1/analytics/jobs - first LIVE widget resource: catalog (git) + state (DB). Shape = fixtures/analytics.jobs.json */
    public function jobs(JobCatalog $catalog, ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $states = DB::table('analysis_job_states')->get()->keyBy('job_key');
        $rows = [];
        foreach ($catalog->all() as $key => $job) {
            $s = $states[$key] ?? null;
            $circuitOpen = RunPlanner::circuitOpenUntil($job, ['consecutive_failures' => $s->consecutive_failures ?? 0, 'last_failure_at_s' => $s->last_failure_at_s ?? null]);
            $rows[] = [
                'job' => $key,
                'executor' => $job['executor'],
                'triggers' => implode(', ', array_map(
                    static fn (array $t): string => $t['type'] . (isset($t['every_s']) ? " {$t['every_s']}s" : (isset($t['min_interval_s']) ? " {$t['min_interval_s']}s" : '')),
                    $job['triggers'],
                )),
                'phase' => (string) $job['phase'],
                'state' => match (true) {
                    $job['enabled'] !== true => 'not built',
                    (bool) ($s->paused ?? false) => 'paused',
                    $circuitOpen !== null && time() < $circuitOpen => 'circuit open',
                    default => 'enabled',
                },
                'last_run' => isset($s->last_finished_at_s) ? gmdate('Y-m-d\TH:i:s\Z', (int) $s->last_finished_at_s) : null,
                'last_status' => $s->last_status ?? null,
            ];
        }
        $columns = [];
        foreach (['job' => 'Job', 'executor' => 'Executor', 'triggers' => 'Triggers', 'phase' => 'Phase', 'state' => 'State', 'last_run' => 'Last run', 'last_status' => 'Last status'] as $k => $label) {
            $columns[] = ['key' => $k, 'label' => $label, 'align' => $k === 'phase' ? 'right' : 'left'];
        }

        return ResourceResponse::make($registry, 'analytics.jobs', ['columns' => $columns, 'rows' => $rows], now());
    }

    /** POST /api/v1/analytics/jobs/{key}/run - operator-triggered run; still planned (pause, overlap, budget apply). */
    public function run(string $key, Request $request, JobCatalog $catalog, AnalyticsTick $tick, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('operations.manage');
        abort_if($catalog->find($key) === null, 404);

        $requestId = (string) ($request->header('Idempotency-Key') ?: Str::uuid());
        $result = $tick->run(time(), ['type' => 'manual', 'request_id' => $requestId], $key)[0] ?? null;
        abort_if($result === null, 409, 'This executor is not dispatched from the control plane.');

        if ($result['run_id'] === null) {
            return response()->json(['error' => ['code' => 'not_started', 'reason' => $result['decision']['reason']]], 409);
        }
        DB::transaction(fn () => $audit->record('analytics.run.manual', 'analysis_job', $key, null, ['run_id' => $result['run_id']]));

        return response()->json(['data' => ['run_id' => $result['run_id']]], 202);
    }

    /** POST /api/v1/analytics/jobs/{key}/pause|resume */
    public function pause(string $key, Request $request, JobCatalog $catalog, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('operations.manage');
        abort_if($catalog->find($key) === null, 404);
        $paused = $request->route()->getName() === 'analytics.jobs.pause';
        $reason = $paused ? (string) $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'] : null;

        DB::transaction(function () use ($key, $paused, $reason, $audit): void {
            DB::table('analysis_job_states')->insertOrIgnore(['job_key' => $key]);
            $before = DB::table('analysis_job_states')->where('job_key', $key)->lockForUpdate()->first();
            DB::table('analysis_job_states')->where('job_key', $key)->update(['paused' => $paused, 'paused_reason' => $reason, 'updated_at' => now()]);
            $audit->record($paused ? 'analytics.job.paused' : 'analytics.job.resumed', 'analysis_job', $key, ['paused' => (bool) $before->paused], ['paused' => $paused, 'reason' => $reason]);
        });

        return response()->json(['data' => ['job' => $key, 'paused' => $paused]]);
    }
}
