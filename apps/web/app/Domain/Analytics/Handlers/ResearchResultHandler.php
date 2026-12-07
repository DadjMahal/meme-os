<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Handlers;

use App\Domain\Analytics\RunLedger;
use Illuminate\Support\Facades\DB;

/**
 * Task AN-004: `research.result.v1.<task_type>` closes an analytics run.
 *
 *  ok        -> succeeded, metrics = result, cost as reported (0 for deterministic research)
 *  expired   -> failed with reason "expired"
 *  unknown   -> failed with reason "unknown_task"
 *  error     -> failed with the reported error text
 *  anything else (unknown run, already finished) -> nothing happens (at-least-once delivery)
 */
final class ResearchResultHandler
{
    public function __construct(private readonly RunLedger $ledger)
    {
    }

    /** @param array<string,mixed> $payload research_result payload */
    public function handle(array $payload): string
    {
        $runId = $payload['run_id'] ?? null;
        if (! is_string($runId) || $runId === '') {
            return 'no_run_id';
        }

        $run = DB::table('analysis_runs')->where('id', $runId)->first();
        if ($run === null) {
            return 'unknown_run';
        }
        if (in_array($run->status, ['succeeded', 'failed', 'expired'], true)) {
            return 'already_finished';
        }

        $status = (string) ($payload['status'] ?? '');
        $now = time();

        return match ($status) {
            'ok' => $this->finish($runId, 'succeeded', $now, is_array($payload['result'] ?? null) ? $payload['result'] : []),
            'expired' => $this->finish($runId, 'failed', $now, null, 'expired'),
            'unknown_task' => $this->finish($runId, 'failed', $now, null, 'unknown_task'),
            'error' => $this->finish($runId, 'failed', $now, null, (string) ($payload['error'] ?? 'error')),
            default => 'ignored_status',
        };
    }

    /** @param array<string,mixed>|null $metrics */
    private function finish(string $runId, string $status, int $now, ?array $metrics, ?string $error = null): string
    {
        $this->ledger->finish($runId, $status, $now, $metrics, $error);

        return 'applied';
    }
}
