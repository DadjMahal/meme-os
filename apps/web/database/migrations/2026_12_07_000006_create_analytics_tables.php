<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Continuous analytics plane (ADR-0010): ONE run ledger for every recurring analysis, whatever
 * started it (schedule, agent loop, bus event, operator). Planner fields are integer UNIX seconds
 * (`*_s`) so that PHP and the Python reference planner see exactly the same numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_flags', function (Blueprint $t) {
            $t->string('key', 64)->primary();              // e.g. ai_paused
            $t->jsonb('value');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestampTz('updated_at', 6)->useCurrent();
        });

        Schema::create('analysis_job_states', function (Blueprint $t) {
            $t->string('job_key', 96)->primary();          // contracts/analytics/v1/jobs.json
            $t->boolean('paused')->default(false);         // operator pause (audited)
            $t->string('paused_reason', 255)->nullable();
            $t->jsonb('last_window_start_s')->default('{}'); // {"<trigger index>": window_start_s}
            $t->bigInteger('last_finished_at_s')->nullable();
            $t->unsignedSmallInteger('consecutive_failures')->default(0);
            $t->bigInteger('last_failure_at_s')->nullable();
            $t->uuid('last_run_id')->nullable();
            $t->string('last_status', 16)->nullable();
            $t->timestampTz('updated_at', 6)->useCurrent();
        });

        Schema::create('analysis_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('job_key', 96);
            $t->string('trigger', 16);                     // schedule|agent_loop|event|manual
            $t->string('dedupe_key', 191)->unique();       // idempotency: one row per (job, trigger, window)
            $t->bigInteger('window_start_s');
            $t->bigInteger('window_end_s');
            $t->unsignedInteger('missed_windows')->default(0);
            $t->string('executor', 16);                    // laravel|python|rust|ai_agent
            $t->string('status', 16)->default('claimed');  // claimed|running|succeeded|failed|expired|rejected
            $t->jsonb('metrics')->nullable();              // deterministic output or a pointer to it
            $t->text('error')->nullable();
            $t->string('code_version', 64)->nullable();    // git sha of the executor (spec 3.4)
            $t->unsignedBigInteger('cost_micro_usd')->default(0);
            $t->unsignedInteger('tokens_in')->nullable();
            $t->unsignedInteger('tokens_out')->nullable();
            $t->uuid('correlation_id');
            $t->bigInteger('claimed_at_s');
            $t->bigInteger('finished_at_s')->nullable();
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->index(['job_key', 'claimed_at_s']);
            $t->index(['status', 'claimed_at_s']);
        });

        // What analytics TELLS a human. Numbers live in `facts` (computed by code); `body` only interprets them.
        Schema::create('insights', function (Blueprint $t) {
            $t->id();
            $t->uuid('run_id');
            $t->string('job_key', 96);
            $t->string('subject_type', 32);                // market|wallet|token|cluster|simulation_run|strategy|system
            $t->string('subject_id', 96)->nullable();
            $t->string('kind', 24);                        // ai_interpretation|derived_metric  (UI badge, spec 14.2)
            $t->string('output', 16)->default('insight');  // insight|proposal (a proposal never changes anything by itself)
            $t->string('severity', 8)->default('info');    // info|warn|bad
            $t->string('title', 200);
            $t->text('body')->nullable();
            $t->jsonb('facts');                            // the fact sheet the text was grounded on = evidence
            $t->decimal('confidence', 4, 3)->nullable();
            $t->string('model_ref', 128)->nullable();      // provider/model that wrote it; null for deterministic insights
            $t->string('status', 16)->default('new');      // new|acknowledged|dismissed
            $t->timestampTz('valid_until', 6)->nullable();
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->foreign('run_id')->references('id')->on('analysis_runs');
            $t->index(['subject_type', 'subject_id']);
            $t->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insights');
        Schema::dropIfExists('analysis_runs');
        Schema::dropIfExists('analysis_job_states');
        Schema::dropIfExists('system_flags');
    }
};
