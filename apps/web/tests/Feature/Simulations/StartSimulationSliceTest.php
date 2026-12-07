<?php

namespace Tests\Feature\Simulations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Task W-002, items 1-5: the reference slice (StartSimulation) and its invariants on PostgreSQL.
 *
 * 1. analyst -> 202 and exactly one run / audit / outbox row with one correlation_id, envelope per schema
 * 2. viewer -> 403 and nothing written; guest -> 401
 * 3. a forced outbox failure leaves neither a run nor an audit record (one transaction)
 * 4. audit_events rejects UPDATE and DELETE at the database level
 * 5. a simulation row with environment != paper is rejected by the database
 */
final class StartSimulationSliceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        $sample = json_decode((string) file_get_contents((string) config('memeos.contracts_path') . '/fixtures/run_config_sample.json'), true, 32, JSON_THROW_ON_ERROR);

        return [
            'mode' => 'historical_replay',
            'dataset_ref' => 'contracts/fixtures/market_events_sample.jsonl',
            'config' => [
                'strategy' => $sample['strategy'],
                'latency' => $sample['latency'],
                'fill' => $sample['fill'],
                'start_cash_quote' => $sample['start_cash_quote'],
            ],
        ];
    }

    public function test_analyst_gets_202_with_one_run_audit_and_outbox_row_sharing_a_correlation_id(): void
    {
        $analyst = $this->user('analyst');
        Sanctum::actingAs($analyst);

        $response = $this->postJson('/api/v1/simulations', $this->payload());

        $response->assertStatus(202);
        $runId = $response->json('data.id');
        $this->assertNotNull($runId);
        $this->assertSame('queued', $response->json('data.status'));
        $this->assertSame('paper', $response->json('data.environment'));

        $this->assertSame(1, DB::table('simulation_runs')->count());
        $this->assertSame(1, DB::table('audit_events')->count());
        $this->assertSame(1, DB::table('outbox_messages')->count());

        $run = DB::table('simulation_runs')->first();
        $this->assertSame('paper', $run->environment);
        $this->assertSame('queued', $run->status);
        $this->assertSame((string) $analyst->id, (string) $run->requested_by);

        $audit = DB::table('audit_events')->first();
        $this->assertSame('simulation.started', $audit->action);
        $this->assertSame('simulation_run', $audit->entity_type);
        $this->assertSame($runId, $audit->entity_id);
        $this->assertSame((string) $analyst->id, (string) $audit->actor_id);
        $this->assertSame('analyst', $audit->actor_role);

        $outbox = DB::table('outbox_messages')->first();
        $this->assertSame('sim.cmd.v1.start', $outbox->subject);
        $this->assertSame('pending', $outbox->status);
        $this->assertSame(0, (int) $outbox->attempts);

        // One correlation id travels through the run, the audit record and the command.
        $envelope = json_decode((string) $outbox->envelope, true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($run->correlation_id, $audit->correlation_id);
        $this->assertSame($run->correlation_id, $envelope['correlation_id']);
        $this->assertSame($outbox->id, $envelope['message_id']);
        $this->assertSame('sim.cmd.v1.start', $envelope['message_type']);
        $this->assertSame($runId, $envelope['payload']['run_id']);

        // Every key the envelope schema requires is present (contracts/envelope/v1/envelope.schema.json).
        $schema = json_decode((string) file_get_contents((string) config('memeos.contracts_path') . '/envelope/v1/envelope.schema.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($schema['required'] as $key) {
            $this->assertArrayHasKey($key, $envelope, "envelope is missing required key {$key}");
        }
        $this->assertSame([], array_diff(array_keys($envelope), array_keys($schema['properties'])), 'envelope has keys the schema forbids');
        $this->assertIsInt($envelope['produced_at_us']);
        $this->assertIsInt($envelope['deadline_us']);
        $this->assertGreaterThan($envelope['produced_at_us'], $envelope['deadline_us']);
        $this->assertSame('web', $envelope['producer']);
        $this->assertSame(['actor_id', 'actor_role', 'request_id'], array_keys($envelope['audit']));
    }

    public function test_viewer_gets_403_and_nothing_is_written(): void
    {
        Sanctum::actingAs($this->user('viewer'));

        $this->postJson('/api/v1/simulations', $this->payload())->assertStatus(403);

        $this->assertSame(0, DB::table('simulation_runs')->count());
        $this->assertSame(0, DB::table('audit_events')->count());
        $this->assertSame(0, DB::table('outbox_messages')->count());
    }

    public function test_guest_gets_401(): void
    {
        $this->postJson('/api/v1/simulations', $this->payload())->assertStatus(401);

        $this->assertSame(0, DB::table('simulation_runs')->count());
        $this->assertSame(0, DB::table('outbox_messages')->count());
    }

    public function test_outbox_failure_rolls_back_the_run_and_the_audit_record(): void
    {
        Sanctum::actingAs($this->user('analyst'));

        // Force the third step of the transaction (outbox insert) to fail inside PostgreSQL.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION memeos_test_fail_outbox() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'forced outbox failure';
            END; $$ LANGUAGE plpgsql;
            CREATE TRIGGER memeos_test_fail_outbox BEFORE INSERT ON outbox_messages
                FOR EACH ROW EXECUTE FUNCTION memeos_test_fail_outbox();
        SQL);

        try {
            $response = $this->postJson('/api/v1/simulations', $this->payload());
            $this->assertGreaterThanOrEqual(400, $response->status());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS memeos_test_fail_outbox ON outbox_messages');
            DB::unprepared('DROP FUNCTION IF EXISTS memeos_test_fail_outbox()');
        }

        $this->assertSame(0, DB::table('simulation_runs')->count(), 'the run must be rolled back');
        $this->assertSame(0, DB::table('audit_events')->count(), 'the audit record must be rolled back');
        $this->assertSame(0, DB::table('outbox_messages')->count());
    }

    public function test_audit_events_are_append_only_in_the_database(): void
    {
        Sanctum::actingAs($this->user('analyst'));
        $this->postJson('/api/v1/simulations', $this->payload())->assertStatus(202);
        $this->assertSame(1, DB::table('audit_events')->count());

        $updateFailed = false;
        try {
            DB::transaction(static fn () => DB::table('audit_events')->update(['action' => 'tampered']));
        } catch (\Throwable $e) {
            $updateFailed = true;
        }
        $this->assertTrue($updateFailed, 'UPDATE on audit_events must be rejected by the database');
        $this->assertSame('simulation.started', DB::table('audit_events')->value('action'));

        $deleteFailed = false;
        try {
            DB::transaction(static fn () => DB::table('audit_events')->delete());
        } catch (\Throwable $e) {
            $deleteFailed = true;
        }
        $this->assertTrue($deleteFailed, 'DELETE on audit_events must be rejected by the database');
        $this->assertSame(1, DB::table('audit_events')->count());
    }

    public function test_a_simulation_row_with_another_environment_is_rejected_by_the_database(): void
    {
        $analyst = $this->user('analyst');

        $rejected = false;
        try {
            // Nested DB::transaction = SAVEPOINT, so a rejected statement does not poison the test transaction.
            DB::transaction(static fn () => DB::table('simulation_runs')->insert([
                'id' => '00000000-0000-4000-8000-000000000001',
                'mode' => 'live_paper',
                'status' => 'queued',
                'environment' => 'live',
                'dataset_ref' => 'nope',
                'config' => json_encode([]),
                'requested_by' => $analyst->id,
                'correlation_id' => '00000000-0000-4000-8000-000000000002',
            ]));
        } catch (\Throwable $e) {
            $rejected = true;
        }

        $this->assertTrue($rejected, "simulation_runs must accept environment = 'paper' only");
        $this->assertSame(0, DB::table('simulation_runs')->count());
    }
}
