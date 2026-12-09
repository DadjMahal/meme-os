<?php

declare(strict_types=1);

namespace App\Domain\Shared\Bus;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Task W-035 (ADR-0026): exactly-once APPLICATION of an at-least-once delivery.
 *
 * LEAD CODE, written without a PHP interpreter. Fix what PHP rejects; do not change the semantics.
 *
 * The defect this replaces (lead review Z-9): the inbox row was committed in its own transaction BEFORE
 * the module handler ran. When the handler failed afterwards, the redelivered message looked like a
 * duplicate, was acknowledged and was lost for good: a simulation stayed `queued` with nothing in the logs.
 *
 * Rule: the inbox row, the handler's writes and (for rejects) the dead-letter outbox row commit together
 * or not at all. The caller acknowledges the broker only after process() returned.
 */
final class InboxProcessor
{
    public const APPLIED = 'applied';
    public const DUPLICATE = 'duplicate';
    public const DEAD_LETTERED = 'dead_lettered';

    /**
     * @param callable(array<string,mixed>): ?string $reject  reason when the envelope can never be applied
     *                                                        (contract violation); null when it is acceptable
     * @param callable(array<string,mixed>): void $apply      owning module handler; a throw rolls everything
     *                                                        back and the message is redelivered
     * @param callable(string, array<string,mixed>, string): void $deadLetter  enqueue `dlq.<subject>` through
     *                                                        the Outbox; runs inside the same transaction
     */
    public function process(string $subject, string $body, callable $reject, callable $apply, callable $deadLetter): string
    {
        $envelope = json_decode($body, true);
        $messageId = is_array($envelope) ? (string) ($envelope['message_id'] ?? '') : '';
        $key = is_array($envelope) ? (string) ($envelope['idempotency_key'] ?? '') : '';

        if ($messageId === '' || $key === '') {
            // Not an envelope: it can never succeed. The inbox row is keyed by the body hash, so a
            // redelivery of the same garbage does not create a second dead-letter row.
            $reason = is_array($envelope) ? 'envelope_missing_id' : 'envelope_invalid_json';
            $rawKey = 'raw:' . hash('sha256', $body);

            return DB::transaction(function () use ($subject, $body, $reason, $rawKey, $deadLetter): string {
                if (! $this->remember((string) Str::uuid(), $subject, $rawKey)) {
                    return self::DUPLICATE;
                }
                $deadLetter($subject, ['raw' => mb_substr($body, 0, 4000)], $reason);

                return self::DEAD_LETTERED;
            });
        }

        return DB::transaction(function () use ($subject, $envelope, $messageId, $key, $reject, $apply, $deadLetter): string {
            if (! $this->remember($messageId, $subject, $key)) {
                return self::DUPLICATE;
            }

            $reason = $reject($envelope);
            if ($reason !== null) {
                $deadLetter($subject, $envelope, $reason);

                return self::DEAD_LETTERED;
            }

            $apply($envelope);

            return self::APPLIED;
        });
    }

    /** true = first time we see this message; false = already applied (unique index decides, not a SELECT). */
    private function remember(string $messageId, string $subject, string $idempotencyKey): bool
    {
        return DB::table('inbox_messages')->insertOrIgnore([
            'message_id' => $messageId,
            'subject' => $subject,
            'idempotency_key' => $idempotencyKey,
        ]) === 1;
    }
}
