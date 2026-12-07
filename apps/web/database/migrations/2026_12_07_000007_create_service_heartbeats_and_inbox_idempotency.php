<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task W-005 / W-006: what the bus consumer needs beyond the lead's schema.
 *
 *  - inbox_messages gets the `idempotency_key` that the envelope (not the transport) guarantees, so a
 *    re-delivered command with a new message_id but the same key is still processed once;
 *  - service_heartbeats stores the newest heartbeat per (service, instance). Written by the bus
 *    consumer for Rust/Python and directly by the Laravel processes (W-006).
 *
 * This is a NEW migration: already shipped migrations are never edited (AGENTS.md §5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $t) {
            $t->string('idempotency_key', 191)->nullable()->unique();
        });

        Schema::create('service_heartbeats', function (Blueprint $t) {
            $t->string('service', 32);
            $t->string('instance', 64);
            $t->string('version', 64);
            $t->string('status', 16);                       // ok | degraded
            $t->bigInteger('at_us');                        // sender clock, UTC microseconds
            $t->jsonb('details')->nullable();
            $t->timestampTz('received_at', 6)->useCurrent();
            $t->primary(['service', 'instance']);
            $t->index(['service', 'at_us']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_heartbeats');
        Schema::table('inbox_messages', function (Blueprint $t) {
            $t->dropUnique(['idempotency_key']);
            $t->dropColumn('idempotency_key');
        });
    }
};
