<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Analytics\Handlers\ResearchResultHandler;
use App\Domain\Shared\Bus\Envelope;
use App\Domain\Shared\Bus\InboxProcessor;
use App\Domain\Shared\Bus\JetStreamPuller;
use App\Domain\Shared\Bus\Outbox;
use App\Domain\Shared\RequestContext;
use App\Domain\Simulations\Handlers\SimEventHandler;
use App\Domain\Ui\Handlers\HeartbeatRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Task W-005, rebuilt for W-035 (ADR-0022, ADR-0026).
 *
 * The entry door for everything that comes back over the bus, now on the official client only:
 *   - reading: `JetStreamPuller` joins the durable pull consumers declared in `contracts/nats/consumers.json`
 *     (the protocol is spoken by `basis-company/nats`, never by this class — Q-12);
 *   - applying: `InboxProcessor` commits the inbox row, the handler's writes and a dead-letter row in ONE
 *     transaction, so a handler that throws is redelivered instead of being mistaken for a duplicate (Z-9);
 *   - acking: the broker is acknowledged only after that transaction committed; a throw is `nack`ed;
 *   - heartbeats (`sys.health.v1.>`) stay a core subscription: losing one is acceptable (ADR-0014 п.1).
 */
final class BusConsumeCommand extends Command
{
    protected $signature = 'bus:consume
        {--once : read what is available and exit (tests, CI)}
        {--timeout=10 : how long --once waits for messages, seconds}';

    protected $description = 'Consume sim events, research results and heartbeats into the inbox';

    /** Only telemetry stays on a core subscription (ADR-0014 point 1: a lost heartbeat is acceptable). */
    private const TELEMETRY_SUBJECT = 'sys.health.v1.>';

    public function handle(SimEventHandler $simEvents, ResearchResultHandler $research, HeartbeatRecorder $heartbeats): int
    {
        $url = (string) config('memeos.bus.nats_url');
        $once = (bool) $this->option('once');

        if (! $once) {
            $this->recordOwnHeartbeat();
        }

        // A long-running consumer reconnects instead of dying with the broker: state lives in the
        // inbox table and in JetStream, so reconnecting is always safe.
        while (true) {
            $code = $this->consumeOnce($url, $once, $simEvents, $research, $heartbeats);
            if ($once || $code !== self::FAILURE) {
                return $code;
            }
            $this->warn('bus:consume: reconnecting in 2 s');
            sleep(2);
        }
    }

    private function consumeOnce(string $url, bool $once, SimEventHandler $simEvents, ResearchResultHandler $research, HeartbeatRecorder $heartbeats): int
    {
        $puller = new JetStreamPuller($url);
        $puller->onTelemetry(self::TELEMETRY_SUBJECT, function (string $subject, string $body) use ($heartbeats): void {
            $this->handleTelemetry($subject, $body, $heartbeats);
        });

        $consumers = $this->consumers();
        if ($consumers === []) {
            $this->error('bus:consume has no consumers for apps/web in contracts/nats/consumers.json');

            return self::FAILURE;
        }

        $deadline = microtime(true) + ($once ? max(1, (int) $this->option('timeout')) : PHP_FLOAT_MAX);
        $processed = 0;

        try {
            while (microtime(true) < $deadline) {
                $seen = 0;

                foreach ($consumers as $consumer) {
                    // ADR-0014: durable pull consumer, explicit ack. The consumer is created by nats-init.
                    $messages = $puller->fetch($consumer['stream'], $consumer['durable'], 16, 0.5);
                    $seen += count($messages);

                    foreach ($messages as $message) {
                        $subject = (string) $message->subject;
                        $body = (string) ($message->payload->body ?? '');

                        try {
                            $outcome = $this->handleMessage($subject, $body, $simEvents, $research, $heartbeats);
                            $this->line(sprintf('%s %s -> %s', gmdate('H:i:s'), $subject, $outcome));
                            $processed++;
                            // Applied, duplicate or dead-lettered: all three are done with this message.
                            $message->ack();
                        } catch (Throwable $e) {
                            // No ack: JetStream redelivers up to max_deliver, the transaction above rolled back.
                            $this->error($subject.': '.$e->getMessage());
                            Log::error('bus.consume.failed', ['subject' => $subject, 'error' => $e->getMessage()]);
                            $message->nack();
                        }
                    }
                }

                if ($once && $seen === 0) {
                    // fetch() already waited; one empty round in --once means there was nothing to read.
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->error('bus:consume cannot reach NATS: '.$e->getMessage());
            $puller->reset();

            return self::FAILURE;
        }

        if ($once) {
            $this->info("bus:consume --once processed {$processed} message(s)");
        }

        return self::SUCCESS;
    }

    /**
     * Durable consumers this service owns, from contracts/nats/consumers.json (ADR-0014 point 2).
     *
     * @return array<string, array{stream: string, durable: string, filter: string, api_subject: string}>
     */
    private function consumers(): array
    {
        $path = rtrim((string) config('memeos.contracts_path', '/contracts'), '/').'/nats/consumers.json';
        if (! is_file($path)) {
            return [];
        }
        $doc = json_decode((string) file_get_contents($path), true);
        $out = [];
        foreach ($doc['consumers'] ?? [] as $consumer) {
            if (($consumer['owner'] ?? '') !== 'apps/web') {
                continue;
            }
            $key = $consumer['durable'];
            $out[$key] = [
                'stream' => (string) $consumer['stream'],
                'durable' => (string) $consumer['durable'],
                'filter' => (string) $consumer['filter_subject'],
                'api_subject' => sprintf('$JS.API.CONSUMER.MSG.NEXT.%s.%s', $consumer['stream'], $consumer['durable']),
            ];
        }

        return $out;
    }

    /** One message -> InboxProcessor (inbox + handler + DLQ in one transaction). Returns the outcome for the log. */
    public function handleMessage(string $subject, string $body, SimEventHandler $simEvents, ResearchResultHandler $research, HeartbeatRecorder $heartbeats): string
    {
        if (str_starts_with($subject, 'sys.health.v1.')) {
            return $this->handleTelemetry($subject, $body, $heartbeats);
        }

        $applied = 'applied';
        $reason = null;

        // 1. the contract check: a payload that can never be applied is dead-lettered, not retried forever.
        $reject = function (array $envelope) use ($subject, &$reason): ?string {
            $schemaFile = match (true) {
                str_starts_with($subject, 'sim.evt.v1.') => 'events/v1/sim_event.schema.json',
                str_starts_with($subject, 'research.result.v1.') => 'events/v1/research_result.schema.json',
                default => null,
            };
            $reason = $this->validatePayload($schemaFile, $envelope['payload'] ?? null);

            return $reason;
        };

        // 2. the owning module. A throw rolls the inbox row back and the message is redelivered (Z-9).
        $apply = function (array $envelope) use ($subject, $simEvents, $research, &$applied): void {
            $payload = (array) ($envelope['payload'] ?? []);
            $outcome = match (true) {
                str_starts_with($subject, 'sim.evt.v1.') => $simEvents->handle($payload),
                str_starts_with($subject, 'research.result.v1.') => $research->handle($payload),
                default => 'no_handler',
            };
            if (is_string($outcome) && $outcome !== '') {
                $applied = $outcome;
            }
        };

        $deadLetter = function (string $dlqSubject, array $envelope, string $why): void {
            $this->deadLetter($dlqSubject, $envelope, $why);
        };

        $outcome = app(InboxProcessor::class)->process($subject, $body, $reject, $apply, $deadLetter);

        if ($outcome === InboxProcessor::APPLIED) {
            // AN-003: an APPLIED event may be the ``interesting`` half of an analytics trigger. This runs after the
            // inbox transaction committed, so a planner that fails here cannot roll back the applied event; and a
            // hundred events in one debounce bucket lose the dedupe race to the first one and cost one extra pass.
            $this->fireEventTriggers($subject);
        }

        return match ($outcome) {
            InboxProcessor::APPLIED => $applied,
            InboxProcessor::DUPLICATE => 'duplicate_skipped',
            default => 'dlq:'.($reason ?? 'contract'),
        };
    }

    /** AN-003: hand the subject to the planner; a subject no job listens for is a no-op and logs nothing. */
    private function fireEventTriggers(string $subject): void
    {
        try {
            $reacted = app(\App\Domain\Analytics\EventTrigger::class)->fire($subject);
            foreach ($reacted as $row) {
                if ($row['run_id'] !== null) {
                    $this->line(sprintf('  analytics %s <- %s (%s)', $row['job'], $subject, $row['decision']['reason'] ?? 'event'));
                }
            }
        } catch (Throwable $e) {
            // Analytics must never be able to fail the ingest path: the event is already committed.
            Log::warning('bus.consume.event_trigger_failed', ['subject' => $subject, 'error' => $e->getMessage()]);
        }
    }

    /** Heartbeats carry no envelope: an upsert of the newest value, never a dead letter. */
    private function handleTelemetry(string $subject, string $body, HeartbeatRecorder $heartbeats): string
    {
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return 'heartbeat_invalid_json';
        }
        $heartbeats->record($payload);

        return 'heartbeat_recorded';
    }

    /** @param array<string,mixed> $envelope */
    private function deadLetter(string $subject, array $envelope, string $reason): void
    {
        $ctx = app(RequestContext::class);
        $dlqSubject = 'dlq.' . $subject;

        DB::transaction(function () use ($ctx, $dlqSubject, $envelope, $reason): void {
            app(Outbox::class)->enqueue($dlqSubject, Envelope::command(
                messageType: $dlqSubject,
                payload: ['reason' => $reason, 'original' => $envelope],
                ctx: $ctx,
                idempotencyKey: 'dlq:' . (string) ($envelope['message_id'] ?? Str::uuid()),
                ttlSeconds: 86400,
            ));
        });
    }

    /**
     * Minimal contract check without a schema library: required keys present, no unknown top-level keys,
     * required sub-object keys present when the sub-object is not null, enum values honoured.
     */
    private function validatePayload(?string $schemaFile, mixed $payload): ?string
    {
        if ($schemaFile === null) {
            return null;
        }
        if (! is_array($payload)) {
            return 'payload_not_object';
        }

        $file = config('memeos.contracts_path') . '/' . $schemaFile;
        $schema = json_decode((string) @file_get_contents((string) $file), true);
        if (! is_array($schema)) {
            throw new RuntimeException("schema not readable: {$file}");
        }

        foreach (($schema['required'] ?? []) as $key) {
            if (! array_key_exists($key, $payload)) {
                return 'missing_' . $key;
            }
        }
        if (($schema['additionalProperties'] ?? true) === false) {
            foreach (array_keys($payload) as $key) {
                if (! array_key_exists((string) $key, $schema['properties'] ?? [])) {
                    return 'unknown_key_' . $key;
                }
            }
        }
        foreach (($schema['properties'] ?? []) as $key => $property) {
            if (isset($property['enum']) && array_key_exists($key, $payload) && $payload[$key] !== null && ! in_array($payload[$key], $property['enum'], true)) {
                return 'enum_' . $key;
            }
            if (($property['type'] ?? null) === 'object' && is_array($payload[$key]) && ($property['additionalProperties'] ?? true) === false) {
                foreach (($property['required'] ?? []) as $required) {
                    if (! array_key_exists($required, $payload[$key])) {
                        return 'missing_' . $key . '.' . $required;
                    }
                }
            }
        }

        return null;
    }

    /**
     * W-006: the Laravel processes write their heartbeat straight into the database (not through NATS:
     * telemetry about this very plane must not depend on it).
     */
    private function recordOwnHeartbeat(): void
    {
        try {
            app(HeartbeatRecorder::class)->record([
                'service' => 'bus-consumer',
                'instance' => gethostname() ?: 'web',
                'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'dev',
                'status' => 'ok',
                'at_us' => (int) (microtime(true) * 1_000_000),
                'details' => ['processed' => 0],
            ]);
        } catch (Throwable $e) {
            Log::warning('bus.consume.heartbeat_failed', ['error' => $e->getMessage()]);
        }
    }
}
