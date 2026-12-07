<?php

declare(strict_types=1);


namespace App\Domain\Shared\Bus;

use App\Domain\Shared\RequestContext;
use Illuminate\Support\Str;

/** PHP mirror of contracts/envelope/v1/envelope.schema.json. */
final readonly class Envelope
{
    /** @param array<string,mixed> $payload */
    public function __construct(
        public string $messageId,
        public string $messageType,
        public int $schemaVersion,
        public string $correlationId,
        public ?string $causationId,
        public string $idempotencyKey,
        public ?int $deadlineUs,
        public int $producedAtUs,
        public string $producer,
        public ?string $actorId,
        public ?string $actorRole,
        public array $payload,
    ) {
    }

    /** @param array<string,mixed> $payload */
    public static function command(
        string $messageType,
        array $payload,
        RequestContext $ctx,
        string $idempotencyKey,
        int $ttlSeconds,
        string $producer = 'web',
    ): self {
        $nowUs = (int) floor(microtime(true) * 1_000_000);

        return new self(
            messageId: (string) Str::uuid(),
            messageType: $messageType,
            schemaVersion: 1,
            correlationId: $ctx->correlationId,
            causationId: null,
            idempotencyKey: $idempotencyKey,
            deadlineUs: $nowUs + $ttlSeconds * 1_000_000,
            producedAtUs: $nowUs,
            producer: $producer,
            actorId: $ctx->actorId,
            actorRole: $ctx->actorRole,
            payload: $payload,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'message_id' => $this->messageId,
            'message_type' => $this->messageType,
            'schema_version' => $this->schemaVersion,
            'correlation_id' => $this->correlationId,
            'causation_id' => $this->causationId,
            'idempotency_key' => $this->idempotencyKey,
            'deadline_us' => $this->deadlineUs,
            'produced_at_us' => $this->producedAtUs,
            'producer' => $this->producer,
            'audit' => [
                'actor_id' => $this->actorId,
                'actor_role' => $this->actorRole,
                'request_id' => $this->correlationId,
            ],
            'payload' => $this->payload,
        ];
    }
}
