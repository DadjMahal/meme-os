<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Jobs;

use App\Domain\AI\AiProviderException;
use App\Domain\Analytics\Agents\AgentRunner;
use App\Domain\Analytics\Agents\FactSheet;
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
                    // AN-021: an agent run is a short, bounded step, not a process. The fact sheet is built here by
                    // deterministic code; the agent only interprets it.
                    $facts = app(FactSheet::class)->build($job, (int) $run->window_start_s, (int) $run->window_end_s);

                    try {
                        $result = app(AgentRunner::class)->step($job, (string) $job['title'], $facts);
                    } catch (AiProviderException $e) {
                        // AI being down must not look like a broken pipeline: the run is failed with the provider's own
                        // reason, and the deterministic side of the system keeps working untouched (spec 18.1).
                        $ledger->finish($this->runId, 'failed', time(), ['facts' => count($facts)], 'ai_unavailable: ' . $e->getMessage());
                        break;
                    }

                    if ($result['status'] !== 'ok') {
                        // The quality gate refused the text. That is a result, not a crash: the run is `rejected` and
                        // the reason is kept, so the review screen can show why nothing was published.
                        DB::table('insights')->insert([
                            'run_id' => $this->runId,
                            'job_key' => $job['key'],
                            'subject_type' => 'system',
                            'subject_id' => null,
                            'kind' => 'ai_interpretation',
                            'output' => 'insight',
                            'severity' => 'bad',
                            'title' => 'Insight rejected: ' . mb_substr((string) $result['reason'], 0, 180),
                            'body' => 'The agent output was discarded before publication; the reason is kept so the rejection is auditable.',
                            'facts' => json_encode($facts, JSON_THROW_ON_ERROR),
                            'model_ref' => null,
                        ]);
                        $ledger->finish($this->runId, 'rejected', time(), ['reason' => $result['reason']], (string) $result['reason']);
                        break;
                    }

                    DB::transaction(function () use ($result, $job): void {
                        DB::table('insights')->insert([
                            'run_id' => $this->runId,
                            'job_key' => $job['key'],
                            'subject_type' => match (true) {
                                str_starts_with($job['key'], 'agent.wallet') => 'wallet',
                                str_starts_with($job['key'], 'agent.token') => 'token',
                                str_starts_with($job['key'], 'agent.fraud') => 'cluster',
                                str_starts_with($job['key'], 'agent.strategy') => 'strategy',
                                str_starts_with($job['key'], 'agent.performance') => 'simulation_run',
                                default => 'market',
                            },
                            'subject_id' => null,
                            'kind' => $result['insight']['kind'],
                            'output' => $result['insight']['output'],
                            'severity' => $result['insight']['severity'],
                            'title' => $result['insight']['title'],
                            'body' => $result['insight']['body'],
                            'facts' => json_encode($result['insight']['facts'], JSON_THROW_ON_ERROR),
                            'model_ref' => $result['model_ref'],
                        ]);
                    });
                    $ledger->finish($this->runId, 'succeeded', time(), ['facts' => count($facts), 'model_ref' => $result['model_ref']]);
                    break;

                default:
                    throw new LogicException("Executor {$job['executor']} is not dispatched from Laravel");
            }
        } catch (Throwable $e) {
            $ledger->finish($this->runId, 'failed', time(), null, $e::class . ': ' . $e->getMessage());
        }
    }
}
