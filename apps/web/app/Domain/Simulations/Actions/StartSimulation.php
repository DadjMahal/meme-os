<?php

declare(strict_types=1);


namespace App\Domain\Simulations\Actions;

use App\Domain\Audit\AuditLogger;
use App\Domain\Shared\Bus\Envelope;
use App\Domain\Shared\Bus\Outbox;
use App\Domain\Shared\Bus\Subjects;
use App\Domain\Shared\RequestContext;
use App\Domain\Simulations\Models\SimulationRun;
use App\Domain\Simulations\SimulationMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * REFERENCE VERTICAL SLICE - copy this shape for every state-changing use case:
 *
 *   controller (validate + authorize)  ->  Action::handle()
 *       DB::transaction {  1. change state   2. audit record   3. outbox command  }
 *   -> 202 Accepted; the Rust engine does the work and reports back over NATS.
 *
 * Laravel never computes simulation numbers itself (spec 13.1) and never waits for the engine
 * inside an HTTP request (spec 18.1).
 */
final class StartSimulation
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly AuditLogger $audit,
        private readonly RequestContext $ctx,
    ) {
    }

    /** @param array{mode:string,dataset_ref:string,config:array<string,mixed>,budget_grid?:list<string>,strategy_version_id?:string|null,dataset_hash?:string|null} $data */
    public function handle(int $requestedBy, array $data): SimulationRun
    {
        return DB::transaction(function () use ($requestedBy, $data): SimulationRun {
            $runId = (string) Str::uuid();
            $config = $data['config'];
            $config['run_id'] = $runId;
            $config['dataset_ref'] = $data['dataset_ref'];
            // S-030: a snapshot is identified by its hash as well as its path. sim-runner recomputes it and
            // refuses a mismatch, so a replay can never silently read a different dataset.
            if (! empty($data['dataset_hash'])) {
                $config['dataset_hash'] = (string) $data['dataset_hash'];
            }

            $run = SimulationRun::query()->create([
                'id' => $runId,
                'mode' => SimulationMode::from($data['mode']),
                'status' => 'queued',
                'environment' => 'paper',
                'strategy_version_id' => $data['strategy_version_id'] ?? null,
                'dataset_ref' => $data['dataset_ref'],
                'config' => $config,
                'budget_grid' => $data['budget_grid'] ?? [],
                'requested_by' => $requestedBy,
                'correlation_id' => $this->ctx->correlationId,
            ]);

            $this->audit->record('simulation.started', 'simulation_run', $runId, null, [
                'mode' => $data['mode'],
                'dataset_ref' => $data['dataset_ref'],
                'strategy_version_id' => $data['strategy_version_id'] ?? null,
            ]);

            $this->outbox->enqueue(Subjects::SIM_START, Envelope::command(
                messageType: Subjects::SIM_START,
                payload: ['run_id' => $runId, 'mode' => $data['mode'], 'config' => $config],
                ctx: $this->ctx,
                idempotencyKey: 'sim-start:' . $runId,
                ttlSeconds: 3600,
            ));

            return $run;
        });
    }
}
