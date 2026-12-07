<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Analytics\AnalyticsTick;
use Illuminate\Console\Command;

/** Scheduled every minute by MemeOsServiceProvider. `--dry-run` prints the plan without claiming anything. */
final class AnalyticsTickCommand extends Command
{
    protected $signature = 'analytics:tick {--dry-run} {--job= : plan a single job}';

    protected $description = 'Plan and enqueue due analytics jobs (ADR-0010)';

    public function handle(AnalyticsTick $tick): int
    {
        $rows = [];
        foreach ($tick->run(time(), ['type' => 'tick'], $this->option('job') ?: null, (bool) $this->option('dry-run')) as $r) {
            $d = $r['decision'];
            $rows[] = [$r['job'], $d['action'], $d['reason'] ?? $d['trigger'], $d['dedupe_key'] ?? '', $r['run_id'] ?? ''];
        }
        $this->table(['job', 'action', 'reason / trigger', 'dedupe_key', 'run_id'], $rows);

        return self::SUCCESS;
    }
}
