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
                // A disabled job says WHY in the catalog; showing the reason here keeps the screen from implying
                // that the job is merely unfinished when the truth is that it would measure nothing.
                'state' => match (true) {
                    $job['enabled'] !== true => isset($job['disabled_reason']) ? 'off: '.$job['disabled_reason'] : 'not built',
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

    /**
     * GET /api/v1/analytics/budgets — AN-020.
     *
     * Every number here is read back from the same ledger the planner decides on (`analysis_runs`), so this screen can
     * never disagree with the runs it summarizes. Caps come from the catalog, not from this file: a budget that is not
     * in `jobs.json` has no cap and therefore reports `null`, not "0 remaining".
     */
    public function budgets(JobCatalog $catalog, ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $dayStart = intdiv(time(), 86400) * 86400;
        $today = DB::table('analysis_runs')->where('claimed_at_s', '>=', $dayStart);

        // Split by executor: a deterministic run is a cheap query, an agent run spends money, and the two caps are
        // different things. Mixing them would make the agent budget look enormous because of the PHP jobs.
        $agentJobs = array_keys(array_filter($catalog->all(), static fn (array $j): bool => $j['executor'] === 'ai_agent'));
        $agentRuns = (int) (clone $today)->whereIn('job_key', $agentJobs)->count();
        $deterministicRuns = (int) (clone $today)->whereNotIn('job_key', $agentJobs)->count();
        $agentCostMicroUsd = (int) (clone $today)->whereIn('job_key', $agentJobs)->sum('cost_micro_usd');

        // Only ENABLED agents can spend, so only their caps are summed. A disabled agent's declared budget is not a
        // limit in force, and counting it would show a big allowance next to zero runs (the "cap 298, used 0" bug).
        $agentRunCap = 0;
        $agentCostCap = 0;
        $enabledAgents = 0;
        foreach ($agentJobs as $key) {
            $job = $catalog->find($key);
            if (($job['enabled'] ?? false) !== true) {
                continue;
            }
            $enabledAgents++;
            $budget = $job['budget'] ?? null;
            if (is_array($budget) && $budget !== []) {
                $agentRunCap += (int) $budget['max_runs_per_day'];
                $agentCostCap += (int) $budget['max_cost_micro_usd_per_day'];
            }
        }

        $failed24h = (int) DB::table('analysis_runs')->where('status', 'failed')->where('finished_at_s', '>=', time() - 86400)->count();
        $paused = (int) DB::table('analysis_job_states')->where('paused', true)->count();
        $rejected = (int) DB::table('analysis_runs')->where('status', 'rejected')->where('finished_at_s', '>=', $dayStart)->count();

        $tiles = [
            ['label' => 'Agent runs today', 'value' => (string) $agentRuns, 'unit' => null, 'state' => $agentRunCap > 0 && $agentRuns >= $agentRunCap ? 'warn' : 'ok', 'hint' => $agentRunCap > 0 ? 'cap ' . $agentRunCap : 'no agent job is enabled'],
            ['label' => 'Agent cost today', 'value' => number_format($agentCostMicroUsd / 1_000_000, 2, '.', ''), 'unit' => 'USD', 'state' => 'ok', 'hint' => 'cap ' . number_format($agentCostCap / 1_000_000, 2, '.', '')],
            ['label' => 'Deterministic runs today', 'value' => (string) $deterministicRuns, 'unit' => null, 'state' => 'ok', 'hint' => 'no cap: they cost no money'],
            ['label' => 'Failed runs 24h', 'value' => (string) $failed24h, 'unit' => null, 'state' => $failed24h === 0 ? 'ok' : 'warn', 'hint' => null],
            ['label' => 'Paused jobs', 'value' => (string) $paused, 'unit' => null, 'state' => $paused === 0 ? 'ok' : 'warn', 'hint' => 'operator pause'],
            ['label' => 'Rejected AI outputs', 'value' => (string) $rejected, 'unit' => null, 'state' => $rejected === 0 ? 'ok' : 'warn', 'hint' => 'schema / grounding'],
        ];

        return ResourceResponse::make(
            $registry,
            'analytics.budgets',
            ['tiles' => $tiles],
            now(),
            null,
            'counted from analysis_runs, the same ledger the planner reads',
        );
    }

    /**
     * GET /api/v1/analytics/insights — AN-030.
     *
     * Insights are what analytics TELLS a person. Two things make this screen honest:
     *   - `kind = ai_interpretation` rows are labelled with the provider/model that wrote them, and while the only
     *     configured provider is `local-stub`, every such row carries the STUB badge (rule L: the reader must be able
     *     to see that no real model answered).
     *   - a row with `kind = derived_metric` is deterministic, so it says so and names no model at all.
     * Nothing is computed here; a rejected run leaves a row whose text is the rejection reason, because "the agent
     * tried and was discarded" is itself a fact worth showing.
     */
    public function insights(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $stubProviders = DB::table('ai_providers')->where('type', 'local')->pluck('key')->all();

        $items = [];
        foreach (DB::table('insights')->orderByDesc('created_at')->limit(50)->get() as $row) {
            $modelRef = $row->model_ref === null ? null : (string) $row->model_ref;
            $providerKey = $modelRef === null ? null : explode('/', $modelRef)[0];
            $isStub = $providerKey !== null && in_array($providerKey, $stubProviders, true);

            $items[] = [
                'title' => (string) $row->title,
                'body' => $row->body === null ? null : (string) $row->body,
                'tag' => (string) $row->job_key,
                'severity' => (string) $row->severity,
                'at' => (new \DateTimeImmutable((string) $row->created_at, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
                'kind' => (string) $row->kind,
                'model_ref' => $modelRef,
                // Rule L: the badge is decided by the provider type, not by a flag someone could forget to set.
                'stub' => $isStub,
                'badge' => $isStub ? 'STUB — не справжній AI' : null,
            ];
        }

        return ResourceResponse::make(
            $registry,
            'analytics.insights',
            ['items' => $items],
            now(),
            null,
            $items === [] ? 'no agent has produced an insight yet' : 'ai_interpretation rows name the model that wrote them; STUB means no real model answered',
        );
    }

    /** GET /api/v1/analytics/jobs/{key} - one job from the catalog, with its disabled reason when it is off. */
    public function job(string $key, JobCatalog $catalog): JsonResponse
    {
        Gate::authorize('simulations.view');

        $job = $catalog->find($key);
        abort_if($job === null, 404);

        return response()->json(['data' => [
            'job' => $key,
            'title' => $job['title'],
            'executor' => $job['executor'],
            'enabled' => $job['enabled'] === true,
            'disabled_reason' => $job['disabled_reason'] ?? null,
        ]]);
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
