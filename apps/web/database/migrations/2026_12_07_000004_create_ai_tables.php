<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;


/** AI Control Center (spec 11). Secrets are NEVER stored here - only `secret_ref` (spec 15.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('key', 64)->unique();            // e.g. "omniroute-main", "deepseek-direct"
            $t->string('type', 24);                     // openai_compatible|omniroute|direct|local|cli
            $t->string('base_url', 512)->nullable();
            $t->string('secret_ref', 255)->nullable();  // reference into the secret store, never the key itself
            $t->string('auth_mode', 24)->default('bearer');
            $t->jsonb('options')->default('{}');
            // Highest data class this provider may receive: public|internal|confidential. "secret" is never sendable.
            $t->string('max_classification', 16)->default('public');
            $t->boolean('enabled')->default(false);
            $t->string('health_state', 16)->default('unknown');
            $t->timestampTz('health_checked_at', 6)->nullable();
            $t->timestampsTz();
        });

        Schema::create('ai_models', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('provider_id')->constrained('ai_providers')->cascadeOnDelete();
            $t->string('model_id', 255);                // exactly as returned by GET /v1/models
            $t->string('display_name')->nullable();
            $t->string('version_tag', 64)->nullable();
            $t->jsonb('capabilities')->default('{}');   // streaming, tools, json_schema, vision, ... (verified by test call)
            $t->jsonb('limits')->default('{}');         // timeout, retries, max_output, concurrency, rate, cost budget
            $t->timestampTz('verified_at', 6)->nullable(); // must be set before use on a production task (spec 11.4)
            $t->timestampsTz();
            $t->unique(['provider_id', 'model_id']);
        });

        Schema::create('ai_task_routes', function (Blueprint $t) {
            $t->string('task_key', 64)->primary();      // wallet.research, token.research, market.brief, ...
            $t->foreignUuid('model_id')->constrained('ai_models');
            $t->foreignUuid('fallback_model_id')->nullable()->constrained('ai_models');
            $t->unsignedInteger('timeout_ms')->default(45000);
            $t->unsignedInteger('max_output_tokens')->default(2000);
            $t->jsonb('output_schema')->nullable();
            $t->jsonb('policy')->default('{}');         // circuit breaker, behaviour on unavailable / rate-limited
            $t->string('classification', 16)->default('public'); // data class of the task input
            $t->boolean('enabled')->default(true);
            $t->timestampsTz();
        });

        Schema::create('ai_requests', function (Blueprint $t) {
            $t->id();
            $t->string('task_key', 64);
            $t->string('provider_key', 64);
            $t->string('model_id', 255);
            $t->string('status', 16);                   // ok|error|timeout|rate_limited|schema_invalid
            $t->string('error_kind', 32)->nullable();
            $t->boolean('fallback_used')->default(false);
            $t->unsignedInteger('latency_ms')->nullable();
            $t->unsignedInteger('tokens_in')->nullable();
            $t->unsignedInteger('tokens_out')->nullable();
            $t->decimal('cost_usd', 12, 6)->nullable();
            $t->string('prompt_version', 64)->nullable(); // prompts themselves are not logged here (spec 13.2)
            $t->uuid('correlation_id')->nullable();
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->index(['task_key', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['ai_requests', 'ai_task_routes', 'ai_models', 'ai_providers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
