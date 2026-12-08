<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Task W-033 (ADR-0023): a run whose terminal event never arrived must not stay open forever.
 *
 * The bus is the fast path; this is the safety net. A run that has been `queued`/`accepted`/`running`
 * longer than the configured deadline is closed as `failed` with `deadline_exceeded`, and the closure is
 * audited. Deterministic on purpose: the deadline is measured from the row's own `created_at`, so the
 * command can run every minute without touching healthy runs.
 */
final class SimReaperCommand extends Command
{
    protected $signature = 'sim:reap {--dry-run : only report what would be closed}';

    protected $description = 'Close simulation runs whose deadline passed without a terminal event (W-033)';

    public function handle(AuditLogger $audit): int
    {
        $deadlineSeconds = (int) config('memeos.simulation_deadline_s', 900);
        $cutoff = now()->subSeconds($deadlineSeconds);

        $stale = DB::table('simulation_runs')
            ->whereIn('status', ['queued', 'accepted', 'running'])
            ->where('created_at', '<', $cutoff)
            ->orderBy('created_at')
            ->limit(200)
            ->get(['id', 'status', 'created_at']);

        if ($stale->isEmpty()) {
            $this->info(sprintf('sim:reap nothing to close (deadline %ds)', $deadlineSeconds));

            return self::SUCCESS;
        }

        foreach ($stale as $run) {
            if ($this->option('dry-run')) {
                $this->line(sprintf('would close %s (%s, created %s)', $run->id, $run->status, $run->created_at));

                continue;
            }

            DB::transaction(function () use ($run, $audit, $deadlineSeconds): void {
                DB::table('simulation_runs')
                    ->where('id', $run->id)
                    ->whereIn('status', ['queued', 'accepted', 'running'])
                    ->update([
                        'status' => 'failed',
                        'summary' => json_encode([
                            'error' => [
                                'code' => 'deadline_exceeded',
                                'message' => sprintf('no terminal event within %ds', $deadlineSeconds),
                            ],
                        ]),
                        'updated_at' => now(),
                    ]);

                $audit->record('simulation.deadline_exceeded', 'simulation_run', (string) $run->id, [
                    'previous_status' => $run->status,
                    'deadline_s' => $deadlineSeconds,
                ]);
            });

            $this->warn(sprintf('closed %s (%s) as failed/deadline_exceeded', $run->id, $run->status));
        }

        return self::SUCCESS;
    }
}
