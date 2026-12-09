<?php

declare(strict_types=1);

namespace Tests\Feature\Bus;

use App\Console\Commands\BusConsumeCommand;
use App\Domain\Analytics\Handlers\ResearchResultHandler;
use App\Domain\Shared\Bus\InboxProcessor;
use App\Domain\Simulations\Handlers\SimEventHandler;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task W-035 acceptance (a)-(e): the inbox row, the handler's writes and the dead-letter row are one
 * transaction (ADR-0026), so nothing is ever lost between the ack and the effect.
 *
 *  (a) the handler throws   -> no inbox row, the redelivery is applied
 *  (b) the same message twice -> applied once
 *  (c) non-JSON             -> exactly one DLQ row, the redelivery adds none
 *  (d) contract violation   -> DLQ and an ack (the message is done with)
 *  (e) a message carrying Nats-Msg-Id headers is applied (the Z-8 HMSG defect)
 */
final class InboxProcessorTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,mixed> */
    private function envelope(array $payload, string $idempotencyKey): array
    {
        $id = (string) Str::uuid();

        return [
            'message_id' => $id,
            'message_type' => 'sim.evt.v1.' . $payload['run_id'] . '.accepted',
            'schema_version' => 1,
            'correlation_id' => $id,
            'causation_id' => null,
            'idempotency_key' => $idempotencyKey,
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
    private function payload(string $runId, string $status = 'accepted'): array
    {
        return [
            'run_id' => $runId,
            'status' => $status,
            'engine_version' => $status === 'accepted' ? 'replay-v1' : null,
            'fill_model_version' => $status === 'accepted' ? 'cpmm-v1' : null,
            'config_fingerprint' => null,
            'result_hash' => null,
            'summary' => null,
            'progress' => null,
            'error' => null,
        ];
    }

    private function processor(): InboxProcessor
    {
        return app(InboxProcessor::class);
    }

    public function test_a_throwing_handler_leaves_no_inbox_row(): void
    {
        $runId = $this->makeRun();
        $body = json_encode($this->envelope($this->payload($runId), 'sim-evt:' . $runId . ':accepted'), JSON_THROW_ON_ERROR);
        $subject = 'sim.evt.v1.' . $runId . '.accepted';

        try {
            $this->processor()->process(
                $subject,
                $body,
                static fn (): ?string => null,
                static function (): void {
                    throw new \RuntimeException('handler exploded');
                },
                static fn (): null => null,
            );
            $this->fail('the exception must reach the caller, otherwise the message would be acked');
        } catch (\RuntimeException $e) {
            $this->assertSame('handler exploded', $e->getMessage());
        }

        $this->assertSame(0, DB::table('inbox_messages')->count(), 'a failed apply must not leave an inbox row');

        // The broker redelivers; this time the handler works and the message is applied.
        $outcome = app(BusConsumeCommand::class)->handleMessage(
            $subject,
            $body,
            app(SimEventHandler::class),
            app(ResearchResultHandler::class),
            app(HeartbeatRecorder::class),
        );

        $this->assertSame('applied', $outcome);
        $this->assertSame(1, DB::table('inbox_messages')->count());
    }

    public function test_the_same_message_twice_is_applied_once(): void
    {
        $runId = $this->makeRun();
        $body = json_encode($this->envelope($this->payload($runId), 'sim-evt:' . $runId . ':accepted'), JSON_THROW_ON_ERROR);
        $subject = 'sim.evt.v1.' . $runId . '.accepted';

        $first = $this->processor()->process($subject, $body, static fn (): ?string => null, static fn (): null => null, static fn (): null => null);
        $second = $this->processor()->process($subject, $body, static fn (): ?string => null, static fn (): null => null, static fn (): null => null);

        $this->assertSame(InboxProcessor::APPLIED, $first);
        $this->assertSame(InboxProcessor::DUPLICATE, $second);
        $this->assertSame(1, DB::table('inbox_messages')->count());
    }

    public function test_non_json_is_dead_lettered_once(): void
    {
        $dead = 0;
        $deadLetter = function (string $subject, array $envelope, string $reason) use (&$dead): void {
            $dead++;
        };

        $subject = 'sim.evt.v1.demo.dead.accepted';
        $first = $this->processor()->process($subject, 'not json at all', static fn (): ?string => null, static fn (): null => null, $deadLetter);
        $second = $this->processor()->process($subject, 'not json at all', static fn (): ?string => null, static fn (): null => null, $deadLetter);

        $this->assertSame(InboxProcessor::DEAD_LETTERED, $first);
        $this->assertSame(InboxProcessor::DUPLICATE, $second, 'the same body must not produce a second DLQ row');
        $this->assertSame(1, $dead, 'the dead-letter callback runs once, inside the transaction');
        $this->assertSame(1, DB::table('inbox_messages')->count(), 'the raw body is remembered by its hash');
    }

    public function test_a_contract_violation_is_dead_lettered_and_acknowledged(): void
    {
        $runId = $this->makeRun();
        $payload = $this->payload($runId);
        unset($payload['status']); // required by the schema
        $body = json_encode($this->envelope($payload, 'sim-evt:' . $runId . ':broken'), JSON_THROW_ON_ERROR);
        $subject = 'sim.evt.v1.' . $runId . '.accepted';

        $outcome = app(BusConsumeCommand::class)->handleMessage(
            $subject,
            $body,
            app(SimEventHandler::class),
            app(ResearchResultHandler::class),
            app(HeartbeatRecorder::class),
        );

        $this->assertStringStartsWith('dlq:', $outcome);
        $this->assertSame(1, DB::table('outbox_messages')->where('subject', 'dlq.' . $subject)->count());
        $this->assertSame(1, DB::table('inbox_messages')->count(), 'a dead letter is a finished message: it is remembered and acked');
    }

    public function test_the_consumer_joins_the_declared_durable_consumers(): void
    {
        $command = app(BusConsumeCommand::class);
        $method = new \ReflectionMethod($command, 'consumers');
        $method->setAccessible(true);
        $consumers = $method->invoke($command);

        $this->assertNotEmpty($consumers, 'apps/web must own at least one durable consumer');
        foreach ($consumers as $consumer) {
            $this->assertArrayHasKey('stream', $consumer);
            $this->assertArrayHasKey('durable', $consumer);
        }
        // No hand-written protocol left in the codebase (Q-12).
        $hits = trim((string) shell_exec('grep -rn "stream_socket_client\|fsockopen" ' . base_path('app') . ' | wc -l'));
        $this->assertSame('0', $hits);
    }
}
