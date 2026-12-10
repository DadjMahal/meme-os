<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Domain\Analytics\Jobs\RunAnalysisJob;
use Illuminate\Support\Str;

/**
 * One pass over the catalog: plan -> claim -> dispatch. Called every minute by the scheduler
 * (`analytics:tick`), by the bus consumer for event triggers (task AN-003) and by the API for manual runs.
 * It only DECIDES and ENQUEUES; the work itself runs in Horizon / Python / the AI gateway.
 */
final class AnalyticsTick
{
    public function __construct(
        private readonly JobCatalog $catalog,
        private readonly RunLedger $ledger,
        private readonly SystemFlags $flags,
    ) {
    }

    /**
     * @param array<string,mixed> $cause {type: tick} | {type: event, subject} | {type: manual, request_id}
     * @return list<array{job:string,decision:array<string,mixed>,run_id:string|null}>
     */
    public function run(int $nowS, array $cause = ['type' => 'tick'], ?string $onlyJob = null, bool $dryRun = false, bool $sweep = true): array
    {
        $jobs = $this->catalog->all();
        // A backfilled tick (`--at` in the future) must not sweep: from a future clock every real run looks
        // stale, and the sweep would expire runs that are perfectly alive.
        if (! $dryRun && $sweep) {
            $this->ledger->expireStale($jobs, $nowS);
        }
        $aiPaused = $this->flags->aiPaused();

        $out = [];
        foreach ($jobs as $key => $job) {
            if ($onlyJob !== null && $key !== $onlyJob) {
                continue;
            }
            if ($job['executor'] === 'rust') {
                continue; // computed and reported by the Rust service itself (task AN-005); catalogued for visibility only
            }
            $ctx = ['now_s' => $nowS, 'ai_paused' => $aiPaused] + $this->ledger->budgetContext($key, $nowS);
            $decision = RunPlanner::plan($job, $this->ledger->state($key), $ctx, $cause);

            $runId = null;
            if ($decision['action'] === 'run' && ! $dryRun) {
                $runId = $this->ledger->claim($job, $decision, $nowS, (string) Str::uuid());
                if ($runId === null) {
                    $decision = ['action' => 'skip', 'reason' => 'already_claimed'];
                } else {
                    // Resource isolation (spec 16): agents never compete with deterministic analytics for workers.
                    RunAnalysisJob::dispatch($runId)->onQueue($job['executor'] === 'ai_agent' ? 'agents' : 'analytics');
                }
            }
            $out[] = ['job' => $key, 'decision' => $decision, 'run_id' => $runId];
        }

        return $out;
    }
}
