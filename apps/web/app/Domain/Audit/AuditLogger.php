<?php

declare(strict_types=1);


namespace App\Domain\Audit;

use App\Domain\Shared\RequestContext;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit trail (spec 15.3). Every mutation of a strategy, model, limit, provider,
 * paper/live mode and every approval MUST call record() in the same DB transaction as the change.
 * The table rejects UPDATE/DELETE/TRUNCATE at the database level.
 */
final class AuditLogger
{
    public function __construct(private readonly RequestContext $ctx)
    {
    }

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     */
    public function record(string $action, string $entityType, string $entityId, ?array $before = null, ?array $after = null): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $this->ctx->actorId,
            'actor_role' => $this->ctx->actorRole,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before' => $before === null ? null : json_encode(self::redact($before), JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode(self::redact($after), JSON_THROW_ON_ERROR),
            'correlation_id' => $this->ctx->correlationId,
        ]);
    }

    /**
     * Defence in depth: secrets must never reach this method, but if they do they are masked.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (preg_match('/(secret(?!_ref)|password|api[_-]?key|private[_-]?key|seed|token$)/i', (string) $key) === 1) {
                $data[$key] = '[REDACTED]';
            }
        }

        return $data;
    }
}
