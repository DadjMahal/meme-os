<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Analytics\Handlers\ResearchResultHandler;
use App\Domain\Shared\Bus\Envelope;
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
 * Task W-005: the entry door for everything that comes back over the bus.
 *
 * Responsibilities, in this order, per message:
 *   1. one transaction: write the envelope into `inbox_messages` (unique idempotency_key)
 *      -> a duplicate is acknowledged and skipped;
 *   2. validate the payload against the contract (`contracts/events/v1/*.schema.json`);
 *      an invalid message goes to `dlq.<subject>` through the Outbox with the reason, and is acked;
 *   3. hand the message to the owning module's handler -> commit -> ack;
 *   4. heartbeats (`sys.health.v1.*`) carry no envelope and are an upsert of the newest value.
 *
 * The NATS side is a plain core subscription on the three families; JetStream keeps the durability and
 * the inbox keeps idempotency, so a consumer restart re-delivers instead of losing messages.
 */
final class BusConsumeCommand extends Command
{
    protected $signature = 'bus:consume
        {--once : read what is available and exit (tests, CI)}
        {--timeout=10 : how long --once waits for messages, seconds}';

    protected $description = 'Consume sim events, research results and heartbeats into the inbox';

    private const SUBJECTS = ['sim.evt.v1.>', 'research.result.v1.>', 'sys.health.v1.>'];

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
        try {
            $socket = $this->connect($url);
        } catch (Throwable $e) {
            $this->error('bus:consume cannot reach NATS: ' . $e->getMessage());

            return self::FAILURE;
        }

        foreach (self::SUBJECTS as $subject) {
            $this->send($socket, 'SUB ' . $subject . ' 1');
        }
        $this->send($socket, 'PING');

        $deadline = microtime(true) + ($once ? max(1, (int) $this->option('timeout')) : PHP_FLOAT_MAX);
        $processed = 0;
        $broken = false;

        while (microtime(true) < $deadline) {
            $ready = [$socket];
            $write = null;
            $except = null;
            $n = @stream_select($ready, $write, $except, $once ? 1 : 5);
            if ($n === false) {
                break;
            }
            if ($n === 0) {
                continue;
            }

            $line = fgets($socket);
            if ($line === false) {
                $this->warn('NATS connection closed');
                $broken = true;
                break;
            }
            $line = rtrim($line, "\r\n");

            if (str_starts_with($line, 'PING')) {
                $this->send($socket, 'PONG');

                continue;
            }
            if (str_starts_with($line, '-ERR')) {
                $this->error('NATS: ' . $line);
                $broken = true;
                break;
            }
            if (! str_starts_with($line, 'MSG ')) {
                continue;
            }

            $fields = preg_split('/\s+/', $line);
            $subject = $fields[1];
            $size = (int) end($fields);
            $payload = $this->readBytes($socket, $size + 2);
            if ($payload === null) {
                $broken = true;
                break;
            }
            $body = substr($payload, 0, $size);

            try {
                $outcome = $this->handleMessage($subject, $body, $simEvents, $research, $heartbeats);
                $this->line(sprintf('%s %s -> %s', gmdate('H:i:s'), $subject, $outcome));
                $processed++;
            } catch (Throwable $e) {
                // The message is NOT acked in the failure path: JetStream re-delivers it.
                $this->error($subject . ': ' . $e->getMessage());
                Log::error('bus.consume.failed', ['subject' => $subject, 'error' => $e->getMessage()]);
            }
        }

        @fclose($socket);

        if ($once) {
            $this->info("bus:consume --once processed {$processed} message(s)");
        }

        // A broken connection in long-running mode returns FAILURE so the caller reconnects.
        return $broken && ! $once ? self::FAILURE : self::SUCCESS;
    }

    /** One message -> inbox -> validation -> owning handler. Returns the outcome for the log. */
    public function handleMessage(string $subject, string $body, SimEventHandler $simEvents, ResearchResultHandler $research, HeartbeatRecorder $heartbeats): string
    {
        if (str_starts_with($subject, 'sys.health.v1.')) {
            $payload = json_decode($body, true);
            if (! is_array($payload)) {
                return 'heartbeat_invalid_json';
            }
            $heartbeats->record($payload);

            return 'heartbeat_recorded';
        }

        $envelope = json_decode($body, true);
        if (! is_array($envelope)) {
            return 'envelope_invalid_json';
        }

        $messageId = (string) ($envelope['message_id'] ?? '');
        $idempotencyKey = (string) ($envelope['idempotency_key'] ?? '');
        if ($messageId === '' || $idempotencyKey === '') {
            return 'envelope_missing_id';
        }

        // 1. inbox (unique idempotency_key): the same logical message is applied once.
        $duplicate = DB::transaction(function () use ($messageId, $subject, $idempotencyKey): bool {
            $exists = DB::table('inbox_messages')->where('idempotency_key', $idempotencyKey)->exists();
            if ($exists) {
                return true;
            }
            DB::table('inbox_messages')->insert([
                'message_id' => $messageId,
                'subject' => $subject,
                'idempotency_key' => $idempotencyKey,
            ]);

            return false;
        });

        if ($duplicate) {
            return 'duplicate_skipped';
        }

        // 2. payload contract check.
        $schemaFile = match (true) {
            str_starts_with($subject, 'sim.evt.v1.') => 'events/v1/sim_event.schema.json',
            str_starts_with($subject, 'research.result.v1.') => 'events/v1/research_result.schema.json',
            default => null,
        };
        $payload = $envelope['payload'] ?? null;
        $problem = $this->validatePayload($schemaFile, $payload);
        if ($problem !== null) {
            $this->deadLetter($subject, $envelope, $problem);

            return 'dlq:' . $problem;
        }

        // 3. owning module.
        return match (true) {
            str_starts_with($subject, 'sim.evt.v1.') => $simEvents->handle((array) $payload),
            str_starts_with($subject, 'research.result.v1.') => $research->handle((array) $payload),
            default => 'no_handler',
        };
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

    /** @return resource */
    private function connect(string $url)
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? 'nats';
        $port = (int) ($parts['port'] ?? 4222);

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5.0);
        if ($socket === false) {
            throw new RuntimeException("NATS unreachable at {$host}:{$port} ({$errstr})");
        }
        stream_set_timeout($socket, 5);

        $greeting = fgets($socket);
        if (! str_starts_with((string) $greeting, 'INFO ')) {
            throw new RuntimeException('Unexpected NATS greeting');
        }
        $this->send($socket, 'CONNECT ' . json_encode([
            'verbose' => false,
            'pedantic' => false,
            'tls_required' => false,
            'name' => 'memeos-bus-consumer',
            'lang' => 'php',
            'version' => '1.0',
            'protocol' => 1,
            'headers' => true,
            'no_responders' => true,
        ], JSON_THROW_ON_ERROR));

        return $socket;
    }

    /** @param resource $socket */
    private function send($socket, string $payload): void
    {
        fwrite($socket, $payload . "\r\n");
    }

    /** @param resource $socket */
    private function readBytes($socket, int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }

        return $buffer;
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
