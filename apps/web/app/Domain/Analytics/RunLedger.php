<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The run ledger: every execution of every recurring analysis is one row in `analysis_runs`.
 * Idempotency comes from the UNIQUE dedupe_key - two schedulers, a retry or a duplicated bus
 * event can never start the same (job, trigger, window) twice.
 */
final class RunLedger
{
    private const ACTIVE = ['claimed', 'running'];

    /** @return array<string,mixed> state in the shape RunPlanner expects */
    public function state(string $jobKey): array
    {
        $row = DB::table('analysis_job_states')->where('job_key', $jobKey)->first();

        return [
            'paused' => (bool) ($row->paused ?? false),
            'last_window_start_s' => $row === null ? [] : (array) json_decode((string) $row->last_window_start_s, true),
            'last_finished_at_s' => $row->last_finished_at_s ?? null,
            'consecutive_failures' => (int) ($row->consecutive_failures ?? 0),
            'last_failure_at_s' => $row->last_failure_at_s ?? null,
            'running' => DB::table('analysis_runs')->where('job_key', $jobKey)->whereIn('status', self::ACTIVE)->count(),
        ];
    }

    /** @return array{runs_today:int,cost_micro_usd_today:int} UTC day */
    public function budgetContext(string $jobKey, int $nowS): array
    {
        $dayStart = intdiv($nowS, 86400) * 86400;
        $q = DB::table('analysis_runs')->where('job_key', $jobKey)->where('claimed_at_s', '>=', $dayStart);

        return ['runs_today' => (clone $q)->count(), 'cost_micro_usd_today' => (int) (clone $q)->sum('cost_micro_usd')];
    }

    /**
     * Atomically claims the run described by a planner decision.
     *
     * @param array<string,mixed> $job
     * @param array<string,mixed> $decision RunPlanner::plan() result with action = run
     * @return string|null run id, or null when another claimer already owns this dedupe_key
     */
    public function claim(array $job, array $decision, int $nowS, string $correlationId): ?string
    {
        return DB::transaction(function () use ($job, $decision, $nowS, $correlationId): ?string {
            $id = (string) Str::uuid();
            $inserted = DB::table('analysis_runs')->insertOrIgnore([
                'id' => $id,
                'job_key' => $job['key'],
                'trigger' => $decision['trigger'],
                'dedupe_key' => $decision['dedupe_key'],
                'window_start_s' => $decision['window_start_s'],
                'window_end_s' => $decision['window_end_s'],
                'missed_windows' => $decision['missed_windows'],
                'executor' => $job['executor'],
                'status' => 'claimed',
                'correlation_id' => $correlationId,
                'claimed_at_s' => $nowS,
            ]);
            if ($inserted === 0) {
                return null;
            }

            DB::table('analysis_job_states')->insertOrIgnore(['job_key' => $job['key']]);
            if ($decision['trigger'] === 'schedule') {
                $state = DB::table('analysis_job_states')->where('job_key', $job['key'])->lockForUpdate()->first();
                $windows = (array) json_decode((string) $state->last_window_start_s, true);
                $index = explode(':', substr($decision['dedupe_key'], strlen($job['key']) + 1))[1];
                $windows[$index] = $decision['window_start_s'];
                DB::table('analysis_job_states')->where('job_key', $job['key'])
                    ->update(['last_window_start_s' => json_encode((object) $windows), 'updated_at' => now()]);
            }

            return $id;
        });
    }

    public function markRunning(string $runId): bool
    {
        return DB::table('analysis_runs')->where('id', $runId)->where('status', 'claimed')->update(['status' => 'running']) === 1;
    }

    /**
     * Terminal transition. Safe to call twice: only an active run can be finished.
     *
     * @param 'succeeded'|'failed'|'expired'|'rejected' $status  rejected = AI output failed the quality gate
     * @param array<string,mixed>|null $metrics
     */
    public function finish(string $runId, string $status, int $nowS, ?array $metrics = null, ?string $error = null, int $costMicroUsd = 0): void
    {
        DB::transaction(function () use ($runId, $status, $nowS, $metrics, $error, $costMicroUsd): void {
            $run = DB::table('analysis_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->status, self::ACTIVE, true)) {
                return;
            }
            DB::table('analysis_runs')->where('id', $runId)->update([
                'status' => $status,
                'metrics' => $metrics === null ? null : json_encode($metrics, JSON_THROW_ON_ERROR),
                'error' => $error === null ? null : mb_substr($error, 0, 2000),
                'cost_micro_usd' => $costMicroUsd,
                'finished_at_s' => $nowS,
            ]);

            $ok = $status === 'succeeded';
            DB::table('analysis_job_states')->where('job_key', $run->job_key)->update([
                'last_finished_at_s' => $nowS,
                'last_run_id' => $runId,
                'last_status' => $status,
                'consecutive_failures' => $ok ? 0 : DB::raw('consecutive_failures + 1'),
                'last_failure_at_s' => $ok ? DB::raw('last_failure_at_s') : $nowS,
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * A worker that died must not block its job forever through the overlap rule: active runs older
     * than timeout_s + grace become `expired` (counted as a failure, so the circuit breaker sees them).
     *
     * @param array<string,array<string,mixed>> $jobs JobCatalog::all()
     */
    public function expireStale(array $jobs, int $nowS, int $graceS = 120): int
    {
        $expired = 0;
        foreach (DB::table('analysis_runs')->whereIn('status', self::ACTIVE)->get(['id', 'job_key', 'claimed_at_s']) as $run) {
            $timeout = (int) ($jobs[$run->job_key]['timeout_s'] ?? 300);
            if ($run->claimed_at_s + $timeout + $graceS < $nowS) {
                $this->finish($run->id, 'expired', $nowS, null, 'no result within timeout_s + grace');
                $expired++;
            }
        }

        return $expired;
    }
}
