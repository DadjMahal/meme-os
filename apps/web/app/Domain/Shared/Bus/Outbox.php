<?php

declare(strict_types=1);


namespace App\Domain\Shared\Bus;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Transactional outbox (ADR-0004).
 *
 * Domain code NEVER talks to NATS directly. It enqueues an envelope in the SAME database
 * transaction as the state change + audit record; `php artisan bus:relay` publishes it and
 * waits for the JetStream ack. Result: no "state saved but command lost" and no "command sent
 * but transaction rolled back".
 */
final class Outbox
{
    public function enqueue(string $subject, Envelope $envelope): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Outbox::enqueue() must be called inside DB::transaction().');
        }

        DB::table('outbox_messages')->insert([
            'id' => $envelope->messageId,
            'subject' => $subject,
            'envelope' => json_encode($envelope->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
