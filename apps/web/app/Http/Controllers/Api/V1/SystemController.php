<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Simulations\Actions\StartSimulation;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Tasks W-006 and S-001: the first two live system screens and the Simulation Lab table + button.
 *
 * Everything here reads real state. What is not measurable yet is `null` -> the UI prints "unknown"
 * (spec 14.2); it is never a fabricated zero.
 */
final class SystemController
{
    public function __construct(private readonly ResourceRegistry $registry)
    {
    }

    /** W-006: GET /api/v1/system/pulse - operations pulse tiles (shape: fixtures/system.pulse.json). */
    public function pulse(HeartbeatRecorder $heartbeats): JsonResponse
    {
        Gate::authorize('simulations.view');

        $running = $this->value(static fn () => DB::table('simulation_runs')->whereIn('status', ['queued', 'accepted', 'running'])->count());
        $outboxPending = $this->value(static fn () => DB::table('outbox_messages')->where('status', 'pending')->count());
        $outboxFailed = $this->value(static fn () => DB::table('outbox_messages')->where('status', 'failed')->count());
        $aiCost = $this->value(static fn () => (string) DB::table('ai_requests')->where('created_at', '>=', now()->startOfDay())->sum('cost_micro_usd'));

        $aiCostUsd = $aiCost === 'unknown' ? 'unknown' : (string) round(((int) $aiCost) / 1_000_000, 6);

        $tiles = [
            [
                'label' => 'Events / sec',
                'value' => null,
                'unit' => null,
                'state' => 'unknown',
                'hint' => 'no ingestor yet (R-012/R-013 blocked by OD-1)',
            ],
            [
                'label' => 'Ingest lag p95',
                'value' => null,
                'unit' => 'ms',
                'state' => 'unknown',
                'hint' => 'not measured yet',
            ],
            [
                'label' => 'Queue depth',
                'value' => $outboxPending === 'unknown' ? null : (string) $outboxPending,
                'unit' => null,
                'state' => $outboxFailed === 'unknown' || (int) $outboxFailed === 0 ? 'ok' : 'warn',
                'hint' => $outboxFailed === 'unknown' ? 'outbox unreadable' : $outboxFailed . ' failed',
            ],
            [
                'label' => 'Running simulations',
                'value' => $running === 'unknown' ? null : (string) $running,
                'unit' => null,
                'state' => 'ok',
                'hint' => 'paper',
            ],
            [
                'label' => 'AI cost today',
                'value' => $aiCost === 'unknown' ? null : $aiCostUsd,
                'unit' => 'USD',
                'state' => 'ok',
                'hint' => 'agents disabled in this sprint',
            ],
            [
                'label' => 'Risk blocks 24h',
                'value' => null,
                'unit' => null,
                'state' => 'unknown',
                'hint' => 'no live execution exists (ADR-0008)',
            ],
            [
                'label' => 'Clock drift',
                'value' => null,
                'unit' => 'ms',
                'state' => 'unknown',
                'hint' => 'not measured yet',
            ],
        ];

        return ResourceResponse::make($this->registry, 'system.pulse', ['tiles' => $tiles], now(), null, 'live counters from PostgreSQL; unknown where nothing is measured yet');
    }

    /** W-006: GET /api/v1/system/services - heartbeat table (shape: fixtures/system.services.json). */
    public function services(HeartbeatRecorder $heartbeats): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = [];
        $rows[] = $this->row('web (Laravel)', $heartbeats->status('web'), '-');
        $rows[] = $this->row('scheduler', $heartbeats->status('scheduler'), '-');
        $rows[] = $this->row('bus-relay', $heartbeats->status('bus-relay'), '-');
        $rows[] = $this->row('bus-consumer', $heartbeats->status('bus-consumer'), '-');
        $rows[] = $this->row('horizon', $heartbeats->status('horizon'), '-');
        $rows[] = $this->row('sim-runner (Rust)', $heartbeats->status('sim-runner'), '-');
        $rows[] = $this->row('ingestor (Rust)', $heartbeats->status('ingestor'), '-');
        $rows[] = $this->row('research-worker (Python)', $heartbeats->status('research-worker'), '-');

        // Infrastructure: probed directly, not from heartbeats.
        $rows[] = ['service' => 'postgres', 'status' => $this->probe(static fn () => DB::select('select 1')), 'lag' => '-', 'heartbeat' => now()->format('Y-m-d\TH:i:s\Z')];
        $rows[] = ['service' => 'redis', 'status' => $this->probe(static fn () => Redis::connection()->ping()), 'lag' => '-', 'heartbeat' => now()->format('Y-m-d\TH:i:s\Z')];

        // NATS is up if the relay (which publishes to it) has a fresh heartbeat.
        $relay = $heartbeats->status('bus-relay');
        $rows[] = ['service' => 'nats', 'status' => $relay['status'] === 'ok' ? 'ok' : $relay['status'], 'lag' => '-', 'heartbeat' => $relay['last_seen_s'] === null ? null : now()->subSeconds((int) $relay['last_seen_s'])->format('Y-m-d\TH:i:s\Z')];

        return ResourceResponse::make($this->registry, 'system.services', [
            'columns' => [
                ['key' => 'service', 'label' => 'Service', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'lag', 'label' => 'Lag', 'align' => 'right'],
                ['key' => 'heartbeat', 'label' => 'Last heartbeat', 'align' => 'left'],
            ],
            'rows' => $rows,
        ], now(), null, 'heartbeat rule: never seen = unknown, older than 30 s = down');
    }

    /** S-001: GET /api/v1/simulations - the last 50 runs (shape: fixtures/simulations.runs.json). */
    public function simulations(): JsonResponse
    {
        Gate::authorize('simulations.view');

        $rows = DB::table('simulation_runs')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(function ($run): array {
                $summary = $run->summary === null ? null : json_decode((string) $run->summary, true);
                $counters = is_array($summary) ? ($summary['counters'] ?? []) : [];
                $filled = (int) ($counters['filled'] ?? 0);
                $orders = array_sum(array_map(static fn ($v): int => (int) $v, is_array($counters) ? $counters : []));

                return [
                    'run_id' => (string) $run->id,
                    'mode' => (string) $run->mode,
                    'environment' => (string) $run->environment,
                    'status' => (string) $run->status,
                    'strategy' => is_array($run->config ?? null) ? (string) ($run->config['strategy']['kind'] ?? 'unknown') : 'unknown',
                    // Numbers the engine did not report stay null (the UI prints "unknown").
                    'net_pnl_sol' => null,
                    'fill_rate' => $orders > 0 ? (string) round($filled * 100 / $orders, 1) : null,
                    'result_hash' => $run->result_hash === null ? null : substr((string) $run->result_hash, 0, 16),
                ];
            })
            ->all();

        return ResourceResponse::make($this->registry, 'simulations.runs', [
            'columns' => [
                ['key' => 'run_id', 'label' => 'Run', 'align' => 'left'],
                ['key' => 'mode', 'label' => 'Mode', 'align' => 'left'],
                ['key' => 'environment', 'label' => 'Env', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'strategy', 'label' => 'Strategy', 'align' => 'left'],
                ['key' => 'net_pnl_sol', 'label' => 'Net P&L, SOL', 'align' => 'right'],
                ['key' => 'fill_rate', 'label' => 'Fill rate, %', 'align' => 'right'],
                ['key' => 'result_hash', 'label' => 'Result hash', 'align' => 'left'],
            ],
            'rows' => $rows,
        ], now(), null, 'paper runs from simulation_runs; net P&L is not computed by the engine yet (null, never 0)');
    }

    /** S-001: POST /api/v1/simulations/sample - run the committed sample dataset with one click. */
    public function startSample(Request $request, StartSimulation $action): JsonResponse
    {
        Gate::authorize('simulations.create');

        $file = (string) config('memeos.contracts_path') . '/fixtures/run_config_sample.json';
        $config = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);

        // The dataset_ref stays relative to the repo root: sim-runner resolves it inside its allowed roots.
        $run = $action->handle((int) $request->user()->getAuthIdentifier(), [
            'mode' => 'historical_replay',
            'dataset_ref' => 'contracts/fixtures/market_events_sample.jsonl',
            'config' => [
                'strategy' => $config['strategy'],
                'latency' => $config['latency'],
                'fill' => $config['fill'],
                'start_cash_quote' => $config['start_cash_quote'],
            ],
        ]);

        return response()->json(['data' => ['id' => $run->id, 'status' => $run->status]], 202);
    }

    private function probe(callable $fn): string
    {
        try {
            $fn();

            return 'ok';
        } catch (Throwable) {
            return 'down';
        }
    }

    private function value(callable $fn): string
    {
        try {
            return (string) $fn();
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * @param array{status:string,last_seen_s:float|null,instance:string|null,version:string|null,details:mixed} $status
     * @return array<string,string|null>
     */
    private function row(string $label, array $status, string $lag): array
    {
        return [
            'service' => $label,
            'status' => $status['status'] === 'unknown' ? null : $status['status'],
            'lag' => $lag,
            'heartbeat' => $status['last_seen_s'] === null ? null : now()->subSeconds((int) $status['last_seen_s'])->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
