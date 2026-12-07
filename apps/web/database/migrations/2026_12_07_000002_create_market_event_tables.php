<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;


/**
 * Canonical event store (mirror of contracts/events/v1/market_event.schema.json).
 * WRITE OWNER: Rust persister. Laravel only READS these tables (never inserts/updates).
 * Amounts: NUMERIC(40,0) base units. PK includes event_time so the table can become a
 * TimescaleDB hypertable without a rewrite (task D-010, only after measured need - spec 2.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_events', function (Blueprint $t) {
            $t->char('event_id', 64);
            $t->string('source_id', 64);
            $t->string('source_event_id', 255);
            $t->unsignedInteger('revision')->default(0);
            $t->char('supersedes_event_id', 64)->nullable();
            $t->string('event_type', 32);
            $t->string('finality', 16);
            $t->string('chain_id', 32);
            $t->unsignedBigInteger('slot')->nullable();
            $t->unsignedBigInteger('block_number')->nullable();
            $t->string('tx_hash', 128)->nullable();
            $t->unsignedInteger('instruction_index')->nullable();
            $t->unsignedInteger('log_index')->nullable();
            $t->timestampTz('event_time', 6);           // T0
            $t->timestampTz('observed_at', 6);          // T1
            $t->timestampTz('processed_at', 6);         // T2
            $t->string('asset_ref', 192)->nullable();
            $t->string('pool_ref', 192)->nullable();
            $t->string('wallet_ref', 192)->nullable();
            $t->string('side', 8)->nullable();
            $t->decimal('quantity', 40, 0)->nullable();
            $t->decimal('quote_amount', 40, 0)->nullable();
            $t->decimal('fee', 40, 0)->nullable();
            $t->decimal('reserve_base', 40, 0)->nullable();
            $t->decimal('reserve_quote', 40, 0)->nullable();
            $t->unsignedInteger('pool_fee_bps')->nullable();
            $t->jsonb('quality_flags')->default('[]');
            $t->string('payload_ref', 512)->nullable();
            $t->primary(['event_id', 'event_time']);
            $t->index(['pool_ref', 'event_time']);
            $t->index(['wallet_ref', 'event_time']);
            $t->index(['observed_at']);
        });

        Schema::create('wallet_trades', function (Blueprint $t) {
            $t->id();
            $t->foreignId('wallet_id')->constrained('wallets');
            $t->foreignId('token_id')->constrained('tokens');
            $t->string('side', 8);
            $t->decimal('quantity', 40, 0);
            $t->decimal('quote_value', 40, 0);
            $t->decimal('fee', 40, 0)->nullable();
            $t->string('tx_hash', 128)->nullable();
            $t->char('event_id', 64);
            $t->timestampTz('traded_at', 6);
            $t->timestampTz('observed_at', 6);
            $t->unique(['event_id', 'wallet_id']);
            $t->index(['wallet_id', 'traded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_trades');
        Schema::dropIfExists('market_events');
    }
};
