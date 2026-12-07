<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;


return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 24)->default('viewer');  // App\Domain\Identity\Role
        });

        Schema::create('audit_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_id')->nullable();   // no FK on purpose: audit must outlive users
            $t->string('actor_role', 24)->nullable();
            $t->string('action', 96);                         // e.g. simulation.started, ai.route.changed
            $t->string('entity_type', 64);
            $t->string('entity_id', 96);
            $t->jsonb('before')->nullable();
            $t->jsonb('after')->nullable();
            $t->uuid('correlation_id');
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->index(['entity_type', 'entity_id']);
            $t->index(['created_at']);
        });

        // Transactional outbox: the ONLY way Laravel publishes to NATS (ADR-0004).
        Schema::create('outbox_messages', function (Blueprint $t) {
            $t->uuid('id')->primary();                        // = envelope.message_id = Nats-Msg-Id
            $t->string('subject', 255);
            $t->jsonb('envelope');
            $t->string('status', 12)->default('pending');     // pending|sent|failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestampTz('available_at', 6)->useCurrent();
            $t->timestampTz('sent_at', 6)->nullable();
            $t->text('last_error')->nullable();
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->index(['status', 'available_at']);
        });

        // Consumer-side idempotency for messages received from NATS.
        Schema::create('inbox_messages', function (Blueprint $t) {
            $t->string('message_id', 96)->primary();
            $t->string('subject', 255);
            $t->timestampTz('processed_at', 6)->useCurrent();
        });

        if (DB::getDriverName() === 'pgsql') {
            // Append-only audit log (spec 4.3, 15.3): UPDATE / DELETE / TRUNCATE are rejected by the database itself.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION memeos_audit_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'audit_events is append-only';
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER audit_events_no_update_delete BEFORE UPDATE OR DELETE ON audit_events
                    FOR EACH ROW EXECUTE FUNCTION memeos_audit_append_only();
                CREATE TRIGGER audit_events_no_truncate BEFORE TRUNCATE ON audit_events
                    FOR EACH STATEMENT EXECUTE FUNCTION memeos_audit_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('audit_events');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS memeos_audit_append_only()');
        }
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('role');
        });
    }
};
