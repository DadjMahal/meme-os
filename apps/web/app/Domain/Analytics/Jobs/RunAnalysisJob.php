<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Jobs;

use App\Domain\Analytics\Contracts\AnalysisHandler;
use App\Domain\Analytics\JobCatalog;
use App\Domain\Analytics\RunLedger;
use App\Domain\Shared\Bus\Envelope;
use App\Domain\Shared\Bus\Outbox;
use App\Domain\Shared\Bus\Subjects;
use App\Domain\Shared\RequestContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Executes ONE claimed run. Never retried by the queue (tries = 1): a failed run is a ledger fact,
 * and the next attempt is a NEW planner decision (circuit breaker, backoff, budget all apply).
 */
final class RunAnalysisJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $runId)
    {
    }

    public function handle(JobCatalog $catalog, RunLedger $ledger, Outbox $outbox, RequestContext $ctx): void
    {
        if (! $ledger->markRunning($this->runId)) {
            return; // already running / finished: at-least-once delivery is harmless
        }
        $run = DB::table('analysis_runs')->where('id', $this->runId)->first();
        $job = $catalog->find($run->job_key);
        $ctx->correlationId = $run->correlation_id;

        try {
            if ($job === null) {
                throw new LogicException("Job {$run->job_key} is not in the catalog");
            }
            switch ($job['executor']) {
                case 'laravel':
                    /** @var AnalysisHandler $handler */
                    $handler = app('App\\Domain\\Analytics\\Handlers\\' . $job['handler']);
                    $ledger->finish($this->runId, 'succeeded', time(), $handler->run($job, (int) $run->window_start_s, (int) $run->window_end_s));
                    break;

                case 'python':
                    // Hand over through the outbox; the run stays `running` until research.result.v1.* arrives (task AN-004).
                    // D-013: the task carries the job's `params` (a `dataset_ref`, not the rows) so the worker can
                    // read the dataset itself and the result can name what it read.
                    DB::transaction(fn () => $outbox->enqueue(Subjects::researchTask($job['task_type']), Envelope::command(
                        messageType: Subjects::researchTask($job['task_type']),
                        payload: ['run_id' => $this->runId, 'job_key' => $job['key'], 'window_start_s' => (int) $run->window_start_s, 'window_end_s' => (int) $run->window_end_s] + (array) ($job['params'] ?? []),
                        ctx: $ctx,
                        idempotencyKey: 'analysis-run:' . $this->runId,
                        ttlSeconds: (int) $job['timeout_s'],
                    )));
                    break;

                case 'ai_agent':
                    throw new LogicException('AgentRunner wiring is task AN-021; agent jobs stay disabled in the catalog until then.');

                default:
                    throw new LogicException("Executor {$job['executor']} is not dispatched from Laravel");
            }
        } catch (Throwable $e) {
            $ledger->finish($this->runId, 'failed', time(), null, $e::class . ': ' . $e->getMessage());
        }
    }
}
