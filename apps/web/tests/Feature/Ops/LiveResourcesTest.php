<?php

namespace Tests\Feature\Ops;

use App\Domain\Identity\Role;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Block D acceptance: the first live screens are real, role-gated and audited.
 *
 *  S-001  GET /api/v1/simulations for every role; POST /simulations/sample: analyst 202, viewer 403
 *  AN-002 GET /api/v1/analytics/runs shows what the planner really wrote
 *  W-007  audit log: operator 200, analyst 403, no secret values in the response
 *  W-008  kill switch: analyst 403, operator flips the AI switch and the change is audited,
 *         an unreadable flag is reported as paused (fail-closed)
 */
final class LiveResourcesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function sampleRun(User $by, string $status = 'completed'): string
    {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert([
            'id' => $id,
            'mode' => 'historical_replay',
            'status' => $status,
            'environment' => 'paper',
            'dataset_ref' => 'contracts/fixtures/market_events_sample.jsonl',
            'config' => json_encode(['strategy' => ['kind' => 'mirror_wallet']]),
            'summary' => json_encode(['counters' => ['filled' => 2, 'rejected' => 1]]),
            'result_hash' => str_repeat('d', 64),
            'requested_by' => $by->id,
            'correlation_id' => (string) Str::uuid(),
        ]);

        return $id;
    }

    public function test_simulations_table_is_live_and_role_gated(): void
    {
        $analyst = $this->user(Role::Analyst->value);
        $this->sampleRun($analyst);

        Sanctum::actingAs($analyst);
        $response = $this->getJson('/api/v1/simulations')->assertOk();
        $this->assertSame('live', $response->json('meta.source'));
        $this->assertSame('simulations.runs', $response->json('meta.resource'));
        $this->assertCount(1, $response->json('data.rows'));
        // The engine reported two filled of three counted orders.
        $this->assertSame('66.7', $response->json('data.rows.0.fill_rate'));
        $this->assertSame(substr(str_repeat('d', 64), 0, 16), $response->json('data.rows.0.result_hash'));

        // POST /simulations/sample: analyst may, viewer may not.
        $this->postJson('/api/v1/simulations/sample')->assertStatus(202);
        $this->assertSame(2, DB::table('simulation_runs')->count());
        $this->assertSame(1, DB::table('outbox_messages')->count());

        Sanctum::actingAs($this->user(Role::Viewer->value));
        $this->postJson('/api/v1/simulations/sample')->assertStatus(403);
        $this->assertSame(2, DB::table('simulation_runs')->count());
    }

    public function test_analytics_runs_reflect_the_planner_ledger(): void
    {
        Sanctum::actingAs($this->user(Role::Analyst->value));
        $this->artisan('analytics:tick')->assertSuccessful();

        $response = $this->getJson('/api/v1/analytics/runs')->assertOk();
        $this->assertSame('live', $response->json('meta.source'));
        $this->assertGreaterThanOrEqual(1, count($response->json('data.rows')));
        $this->assertSame('ops.outbox_backlog', $response->json('data.rows.0.job'));
        $this->assertSame('succeeded', $response->json('data.rows.0.status'));
        $this->assertNotNull($response->json('data.rows.0.duration'));
    }

    public function test_audit_log_needs_operations_manage_and_carries_no_secrets(): void
    {
        $analyst = $this->user(Role::Analyst->value);
        Sanctum::actingAs($analyst);
        $this->postJson('/api/v1/simulations/sample')->assertStatus(202);

        // analyst: no access
        $this->getJson('/api/v1/ops/audit-log')->assertStatus(403);

        // operator: 200 and the audit trail of the run above
        Sanctum::actingAs($this->user(Role::Operator->value));
        $response = $this->getJson('/api/v1/ops/audit-log')->assertOk();
        $this->assertSame('live', $response->json('meta.source'));
        $body = $response->getContent();
        $this->assertStringContainsString('simulation.started', $body);
        foreach (['secret_ref', 'password', 'api_key', 'private_key'] as $needle) {
            $this->assertStringNotContainsString('"' . $needle . '":', (string) $body);
        }
    }

    public function test_kill_switch_is_live_and_the_ai_pause_is_audited(): void
    {
        $operator = $this->user(Role::Operator->value);

        Sanctum::actingAs($operator);
        $response = $this->getJson('/api/v1/ops/kill-switch')->assertOk();
        $this->assertSame('live', $response->json('meta.source'));
        $pairs = collect($response->json('data.pairs'))->keyBy('k');
        $this->assertSame('PAPER', $pairs['Environment']['v']);
        $this->assertStringContainsString('disabled', (string) $pairs['Live execution']['v']);
        $this->assertSame('running', $pairs['AI agents']['v']);

        $this->postJson('/api/v1/ops/ai-pause', ['paused' => true])->assertOk();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'ai.pause.changed')->count());
        $this->assertSame('paused', collect($this->getJson('/api/v1/ops/kill-switch')->json('data.pairs'))->keyBy('k')['AI agents']['v']);

        // analyst cannot switch anything
        Sanctum::actingAs($this->user(Role::Analyst->value));
        $this->postJson('/api/v1/ops/ai-pause', ['paused' => false])->assertStatus(403);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'ai.pause.changed')->count());
    }

    public function test_an_unreadable_flag_is_reported_as_paused(): void
    {
        $operator = $this->user(Role::Operator->value);
        Sanctum::actingAs($operator);

        // Simulate an unreadable flag table. Postgres aborts the whole transaction on a failed statement,
        // so we wrap it in an explicit SAVEPOINT and roll back to it afterwards (the app itself cannot
        // roll back: it only catches the error, exactly like a real broken connection would behave).
        DB::statement('SAVEPOINT fail_closed');
        DB::unprepared('ALTER TABLE system_flags RENAME TO system_flags_hidden');

        $pairs = collect($this->getJson('/api/v1/ops/kill-switch')->assertOk()->json('data.pairs'))->keyBy('k');
        $this->assertSame('paused', $pairs['AI agents']['v'], 'read failure must fail closed (ADR-0011)');

        DB::statement('ROLLBACK TO SAVEPOINT fail_closed');

        // The rollback restored the real table; the flag itself is readable again.
        $this->assertSame('running', collect($this->getJson('/api/v1/ops/kill-switch')->json('data.pairs'))->keyBy('k')['AI agents']['v']);
    }

    public function test_system_pulse_and_services_report_heartbeat_states(): void
    {
        Sanctum::actingAs($this->user(Role::Viewer->value));

        // 1. never seen -> unknown (null in the payload)
        $services = collect($this->getJson('/api/v1/system/services')->assertOk()->json('data.rows'))->keyBy('service');
        $this->assertSame('sim-runner (Rust)', $services['sim-runner (Rust)']['service']);
        $this->assertNull($services['sim-runner (Rust)']['status'], 'a service without a heartbeat is unknown, never ok');

        // 2. fresh heartbeat -> ok
        app(HeartbeatRecorder::class)->record([
            'service' => 'sim-runner',
            'instance' => 'test',
            'version' => 'test',
            'status' => 'ok',
            'at_us' => (int) (microtime(true) * 1_000_000),
            'details' => null,
        ]);
        $services = collect($this->getJson('/api/v1/system/services')->json('data.rows'))->keyBy('service');
        $this->assertSame('ok', $services['sim-runner (Rust)']['status']);

        // 3. stale heartbeat (>30 s) -> down
        DB::table('service_heartbeats')->where('service', 'sim-runner')->update(['at_us' => (int) ((microtime(true) - 31) * 1_000_000)]);
        $services = collect($this->getJson('/api/v1/system/services')->json('data.rows'))->keyBy('service');
        $this->assertSame('down', $services['sim-runner (Rust)']['status'], 'older than 30 s must read down');

        $pulse = $this->getJson('/api/v1/system/pulse')->assertOk();
        $this->assertSame('live', $pulse->json('meta.source'));
        $this->assertGreaterThanOrEqual(7, count($pulse->json('data.tiles')));
        $tiles = collect($pulse->json('data.tiles'))->keyBy('label');
        $this->assertNull($tiles['Events / sec']['value'], 'nothing measures events/sec yet: null, not 0');
        $this->assertSame('unknown', $tiles['Events / sec']['state']);
    }
}
