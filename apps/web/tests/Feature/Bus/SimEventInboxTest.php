<?php

namespace Tests\Feature\Bus;

use App\Console\Commands\BusConsumeCommand;
use App\Domain\Analytics\Handlers\ResearchResultHandler;
use App\Domain\Simulations\Handlers\SimEventHandler;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task W-005: the consuming side of the bus, tested without NATS (the transport is replaceable, the
 * inbox/DLQ/state-machine rules are not).
 *
 *  - the same envelope twice -> one effect
 *  - completed writes result_hash, versions, config_fingerprint, summary, finished_at
 *  - failed writes the error
 *  - completed then accepted -> stays completed (status never moves backwards)
 *  - an invalid payload -> a dlq.* row in the outbox, and nothing is applied
 *  - every example in contracts/fixtures/bus_examples.json is handled without an exception
 */
final class SimEventInboxTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,mixed> */
    private function envelope(array $payload, string $subject): array
    {
        $id = (string) Str::uuid();

        return [
            'message_id' => $id,
            'message_type' => $subject,
            'schema_version' => 1,
            'correlation_id' => $id,
            'causation_id' => null,
            'idempotency_key' => 'sim-evt:' . $payload['run_id'] . ':' . $payload['status'],
            'deadline_us' => (int) (microtime(true) * 1_000_000) + 60_000_000,
            'produced_at_us' => (int) (microtime(true) * 1_000_000),
            'producer' => 'sim-runner',
            'audit' => ['actor_id' => null, 'actor_role' => null, 'request_id' => null],
            'payload' => $payload,
        ];
    }

    private function makeRun(string $status = 'queued'): string
    {
        $id = (string) Str::uuid();
        DB::table('simulation_runs')->insert([
            'id' => $id,
            'mode' => 'historical_replay',
            'status' => $status,
            'environment' => 'paper',
            'dataset_ref' => 'contracts/fixtures/market_events_sample.jsonl',
            'config' => json_encode(['run_id' => $id]),
            'requested_by' => User::factory()->create()->id,
            'correlation_id' => (string) Str::uuid(),
        ]);

        return $id;
    }

    /** @return array<string,mixed> */
    private function payload(string $runId, string $status, array $overrides = []): array
    {
        return array_merge([
            'run_id' => $runId,
            'status' => $status,
            'engine_version' => $status === 'accepted' ? 'replay-v1' : null,
            'fill_model_version' => $status === 'accepted' ? 'cpmm-v1' : null,
            'config_fingerprint' => null,
            'result_hash' => null,
            'summary' => null,
            'progress' => null,
            'error' => null,
        ], $overrides);
    }

    private function consume(string $subject, array $envelope): string
    {
        return app(BusConsumeCommand::class)->handleMessage(
            $subject,
            json_encode($envelope, JSON_THROW_ON_ERROR),
            app(SimEventHandler::class),
            app(ResearchResultHandler::class),
            app(HeartbeatRecorder::class),
        );
    }

    public function test_the_same_envelope_twice_has_one_effect(): void
    {
        $runId = $this->makeRun();
        $envelope = $this->envelope($this->payload($runId, 'accepted'), 'sim.evt.v1.' . $runId . '.accepted');

        $this->assertSame('applied', $this->consume('sim.evt.v1.' . $runId . '.accepted', $envelope));
        $this->assertSame('duplicate_skipped', $this->consume('sim.evt.v1.' . $runId . '.accepted', $envelope));

        $this->assertSame(1, DB::table('inbox_messages')->count());
        $this->assertSame('accepted', DB::table('simulation_runs')->where('id', $runId)->value('status'));
    }

    public function test_completed_stores_the_engine_result_and_failed_stores_the_error(): void
    {
        $runId = $this->makeRun();

        $this->consume('sim.evt.v1.' . $runId . '.accepted', $this->envelope($this->payload($runId, 'accepted'), 'sim.evt.v1.' . $runId . '.accepted'));

        $summary = [
            'events_total' => 124,
            'orders_total' => 2,
            'counters' => ['filled' => 2],
            'final_cash_quote' => '11484099611',
            'open_positions' => 0,
        ];
        $completed = $this->payload($runId, 'completed', [
            'engine_version' => 'replay-v1',
            'fill_model_version' => 'cpmm-v1',
            'config_fingerprint' => str_repeat('a', 64),
            'result_hash' => 'c35b46f5f2d53efbb739ccb4a3a7a277747a7bf454d253c6ca800a45ca5865fe',
            'summary' => $summary,
        ]);
        $this->assertSame('applied', $this->consume('sim.evt.v1.' . $runId . '.completed', $this->envelope($completed, 'sim.evt.v1.' . $runId . '.completed')));

        $row = DB::table('simulation_runs')->where('id', $runId)->first();
        $this->assertSame('completed', $row->status);
        $this->assertSame($completed['result_hash'], $row->result_hash);
        $this->assertSame('replay-v1', $row->engine_version);
        $this->assertSame('cpmm-v1', $row->fill_model_version);
        $this->assertSame(str_repeat('a', 64), $row->config_fingerprint);
        // Postgres jsonb re-orders keys: compare the decoded value, not the key order.
        $this->assertEquals($summary, json_decode((string) $row->summary, true));
        $this->assertNotNull($row->finished_at);

        $failedRun = $this->makeRun();
        $failed = $this->payload($failedRun, 'failed', ['error' => ['code' => 'dataset_ref_rejected', 'message' => 'ref outside the allowed roots']]);
        $this->consume('sim.evt.v1.' . $failedRun . '.failed', $this->envelope($failed, 'sim.evt.v1.' . $failedRun . '.failed'));

        $row = DB::table('simulation_runs')->where('id', $failedRun)->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame('dataset_ref_rejected', json_decode((string) $row->summary, true)['error']['code']);
        $this->assertNotNull($row->finished_at);
    }

    public function test_a_late_accepted_event_never_pulls_a_completed_run_back(): void
    {
        $runId = $this->makeRun();
        $completed = $this->payload($runId, 'completed', [
            'engine_version' => 'replay-v1',
            'fill_model_version' => 'cpmm-v1',
            'config_fingerprint' => str_repeat('b', 64),
            'result_hash' => str_repeat('c', 64),
            'summary' => ['events_total' => 1, 'orders_total' => 0, 'counters' => [], 'final_cash_quote' => '1', 'open_positions' => 0],
        ]);
        $this->consume('sim.evt.v1.' . $runId . '.completed', $this->envelope($completed, 'sim.evt.v1.' . $runId . '.completed'));

        $late = $this->payload($runId, 'accepted', ['engine_version' => 'replay-v1', 'fill_model_version' => 'cpmm-v1']);
        $envelope = $this->envelope($late, 'sim.evt.v1.' . $runId . '.accepted');
        $envelope['idempotency_key'] = 'sim-evt:' . $runId . ':accepted:late';
        $this->consume('sim.evt.v1.' . $runId . '.accepted', $envelope);

        $row = DB::table('simulation_runs')->where('id', $runId)->first();
        $this->assertSame('completed', $row->status);
        $this->assertSame(str_repeat('c', 64), $row->result_hash);
    }

    public function test_an_invalid_payload_becomes_a_dlq_row_and_is_not_applied(): void
    {
        $runId = $this->makeRun();
        $broken = $this->payload($runId, 'completed');
        unset($broken['result_hash']); // required by the schema

        $outcome = $this->consume('sim.evt.v1.' . $runId . '.completed', $this->envelope($broken, 'sim.evt.v1.' . $runId . '.completed'));

        $this->assertStringStartsWith('dlq:', $outcome);
        $this->assertSame('queued', DB::table('simulation_runs')->where('id', $runId)->value('status'));

        $dlq = DB::table('outbox_messages')->where('subject', 'like', 'dlq.%')->first();
        $this->assertNotNull($dlq, 'an invalid payload must be dead-lettered through the outbox');
        $this->assertSame('dlq.sim.evt.v1.' . $runId . '.completed', $dlq->subject);
        $this->assertStringContainsString('missing_result_hash', (string) $dlq->envelope);
    }

    public function test_every_bus_example_is_handled_without_an_exception(): void
    {
        $examples = json_decode((string) file_get_contents((string) config('memeos.contracts_path') . '/fixtures/bus_examples.json'), true, 32, JSON_THROW_ON_ERROR);

        foreach ($examples['sim_event']['examples'] as $payload) {
            $runId = $this->makeRun();
            $payload['run_id'] = $runId;
            $envelope = $this->envelope($payload, 'sim.evt.v1.' . $runId . '.' . $payload['status']);
            $outcome = $this->consume('sim.evt.v1.' . $runId . '.' . $payload['status'], $envelope);
            $this->assertContains($outcome, ['applied', 'ignored_forward_only', 'duplicate_skipped'], 'sim_event example: ' . json_encode($payload));
        }

        foreach ($examples['heartbeat']['examples'] as $payload) {
            $outcome = app(BusConsumeCommand::class)->handleMessage(
                'sys.health.v1.' . $payload['service'] . '.' . $payload['instance'],
                json_encode($payload, JSON_THROW_ON_ERROR),
                app(SimEventHandler::class),
                app(ResearchResultHandler::class),
                app(HeartbeatRecorder::class),
            );
            $this->assertSame('heartbeat_recorded', $outcome);
        }

        $this->assertGreaterThan(0, DB::table('service_heartbeats')->count());

        foreach ($examples['research_result']['examples'] as $payload) {
            $runId = $this->makeRun();
            $payload['run_id'] = $runId;
            $envelope = $this->envelope($payload, 'research.result.v1.coverage');
            $outcome = $this->consume('research.result.v1.coverage', $envelope);
            $this->assertContains($outcome, ['applied', 'unknown_run'], 'research_result example: ' . json_encode($payload));
        }
    }
}
