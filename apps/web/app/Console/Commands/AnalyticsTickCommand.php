<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Analytics\AnalyticsTick;
use Illuminate\Console\Command;

/**
 * Scheduled every minute by MemeOsServiceProvider.
 *
 * `--at` exists because some jobs have windows far longer than a soak run: a 24-hour schedule would need a day of
 * waiting before its own trigger fires. Planning "as if it were <timestamp>" runs exactly the same code path the
 * scheduler uses (the planner is a pure function of `now`), so a run produced this way still carries its real
 * `schedule`/`agent_loop` trigger — it is a backfill, not a manual start, and the ledger records it as such.
 *
 * A backfilled tick never sweeps stale runs: from a clock in the future, every run that is actually alive looks
 * overdue, and the sweep would expire it.
 */
final class AnalyticsTickCommand extends Command
{
    protected $signature = 'analytics:tick
        {--dry-run : print the plan without claiming anything}
        {--job= : plan a single job}
        {--at= : plan as if the clock read this UNIX timestamp (backfill of long windows)}';

    protected $description = 'Plan and enqueue due analytics jobs (ADR-0010)';

    public function handle(AnalyticsTick $tick): int
    {
        $at = $this->option('at');
        $now = $at === null ? time() : (int) $at;
        if ($now <= 0) {
            $this->error('--at must be a positive UNIX timestamp');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($tick->run($now, ['type' => 'tick'], $this->option('job') ?: null, (bool) $this->option('dry-run'), $at === null) as $r) {
            $d = $r['decision'];
            $rows[] = [$r['job'], $d['action'], $d['reason'] ?? $d['trigger'], $d['dedupe_key'] ?? '', $r['run_id'] ?? ''];
        }
        $this->table(['job', 'action', 'reason / trigger', 'dedupe_key', 'run_id'], $rows);

        return self::SUCCESS;
    }
}
