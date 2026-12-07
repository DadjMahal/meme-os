<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;


/**
 * Catalog tables. WRITE OWNER: Laravel (docs/architecture/ARCHITECTURE.md §5 "Table ownership").
 * Wire ids (asset_id / pool_id / wallet_id in MarketEvent) have the form "<chain_id>:<address>".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chains', function (Blueprint $t) {
            $t->string('id', 32)->primary();            // e.g. "solana"
            $t->string('name');
            $t->string('native_symbol', 16);
            $t->unsignedSmallInteger('native_decimals');
            $t->boolean('enabled')->default(false);
            $t->timestampsTz();
        });

        Schema::create('data_sources', function (Blueprint $t) {
            $t->string('id', 64)->primary();            // e.g. "gmgn", "rpc:primary", "synthetic"
            $t->string('kind', 32);                     // gmgn | rpc | dex_quote | social | internal
            $t->jsonb('capabilities')->default('{}');   // API capability registry (spec 4.1)
            $t->string('health_state', 16)->default('unknown');
            $t->timestampTz('last_ok_at', 6)->nullable();
            $t->timestampsTz();
        });

        Schema::create('wallets', function (Blueprint $t) {
            $t->id();
            $t->string('chain_id', 32);
            $t->string('address', 128);
            $t->jsonb('labels')->default('[]');
            $t->timestampTz('first_seen_at', 6)->nullable();
            $t->timestampTz('last_seen_at', 6)->nullable();
            $t->string('score_version', 32)->nullable();
            $t->jsonb('provenance')->default('{}');
            $t->timestampsTz();
            $t->unique(['chain_id', 'address']);
            $t->foreign('chain_id')->references('id')->on('chains');
        });

        Schema::create('tokens', function (Blueprint $t) {
            $t->id();
            $t->string('chain_id', 32);
            $t->string('mint', 128);                    // contract / mint address
            $t->string('symbol', 64)->nullable();
            $t->unsignedSmallInteger('decimals')->nullable();
            $t->foreignId('deployer_wallet_id')->nullable()->constrained('wallets');
            $t->timestampTz('created_at_chain', 6)->nullable();
            $t->jsonb('metadata')->default('{}');
            // unknown | ok | warning | critical. "unknown" is NOT "ok" (spec 14.2); critical blocks strategies (6.2).
            $t->string('risk_state', 16)->default('unknown');
            $t->timestampsTz();
            $t->unique(['chain_id', 'mint']);
            $t->foreign('chain_id')->references('id')->on('chains');
        });

        Schema::create('pools', function (Blueprint $t) {
            $t->id();
            $t->string('chain_id', 32);
            $t->string('address', 128);
            $t->foreignId('token_id')->constrained('tokens');
            $t->string('quote_asset', 128);
            $t->string('venue', 64);                    // dex / launchpad identifier
            $t->string('model', 32)->default('cpmm');   // pricing model family used by the simulator
            $t->unsignedInteger('fee_bps')->nullable();
            $t->timestampTz('created_at_chain', 6)->nullable();
            $t->timestampsTz();
            $t->unique(['chain_id', 'address']);
        });
    }

    public function down(): void
    {
        foreach (['pools', 'tokens', 'wallets', 'data_sources', 'chains'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
