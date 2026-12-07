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
        Schema::create('strategies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('key', 64)->unique();
            $t->string('name');
            $t->string('class', 64);                    // smart_money_convergence | wallet_copy | ...
            $t->text('description')->nullable();
            $t->foreignId('author_id')->constrained('users');
            $t->timestampsTz();
        });

        // A version is IMMUTABLE once created (spec 10.1). Changing anything = new row.
        Schema::create('strategy_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('strategy_id')->constrained('strategies');
            $t->unsignedInteger('version');
            $t->jsonb('config');                        // signal logic, entry/exit rules, sizing profile
            $t->jsonb('universe')->default('{}');
            $t->jsonb('risk_limits')->default('{}');
            $t->jsonb('execution_profile')->default('{}');
            $t->jsonb('data_versions')->default('{}');  // feature set / fill model / prompt versions
            $t->string('code_ref', 128)->nullable();    // git sha of the strategy code
            $t->char('config_hash', 64);
            // research -> replay -> paper -> stress -> shadow -> live_approved (spec 10.3). Gate only moves forward via audit.
            $t->string('stage', 24)->default('research');
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('created_at', 6)->useCurrent();
            $t->unique(['strategy_id', 'version']);
        });

        Schema::create('simulation_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('mode', 24);                     // historical_replay | live_paper | mirror_copy
            $t->string('status', 16)->default('queued');// queued|accepted|running|completed|failed|cancelled
            $t->string('environment', 8)->default('paper');
            $t->foreignUuid('strategy_version_id')->nullable()->constrained('strategy_versions');
            $t->string('dataset_ref', 512);
            $t->jsonb('config');                        // sim_core RunConfig, exactly as sent to the engine
            $t->jsonb('budget_grid')->default('[]');
            $t->string('fill_model_version', 32)->nullable();
            $t->string('engine_version', 32)->nullable();
            $t->char('config_fingerprint', 64)->nullable(); // returned by the engine
            $t->char('result_hash', 64)->nullable();        // reproducibility proof (spec 18.3)
            $t->jsonb('summary')->nullable();
            $t->foreignId('requested_by')->constrained('users');
            $t->uuid('correlation_id');
            $t->timestampTz('started_at', 6)->nullable();
            $t->timestampTz('finished_at', 6)->nullable();
            $t->timestampsTz();
            $t->index(['status', 'created_at']);
        });

        // WRITE OWNER of paper_orders / paper_fills: Rust sim-runner.
        Schema::create('paper_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('run_id')->constrained('simulation_runs')->cascadeOnDelete();
            $t->unsignedBigInteger('order_seq');
            $t->char('signal_event_id', 64);
            $t->string('pool_ref', 192);
            $t->string('side', 8);
            $t->decimal('amount_in', 40, 0);
            $t->string('reason', 64);
            foreach (['t0', 't1', 't2', 't3', 't4', 't5', 't6'] as $c) {
                $t->timestampTz($c, 6);
            }
            $t->unique(['run_id', 'order_seq']);
        });

        Schema::create('paper_fills', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('order_id')->unique()->constrained('paper_orders')->cascadeOnDelete();
            $t->string('status', 16);                   // filled|partial|rejected|failed|no_route
            $t->string('reject_reason', 48)->nullable();
            $t->decimal('amount_in_used', 40, 0);
            $t->decimal('amount_out', 40, 0);
            $t->decimal('trading_fee_in', 40, 0);
            $t->decimal('adverse_buffer_out', 40, 0);
            $t->unsignedInteger('price_impact_bps');
            $t->decimal('network_fee_native', 40, 0);
            $t->bigInteger('quote_age_us')->nullable();
            $t->string('model_version', 32);
            $t->jsonb('raw_quote')->nullable();         // spec 8.3: keep raw quote + calculation trace
            $t->jsonb('calc_trace')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            // Spec 15.1: paper and live never share tables. These tables can physically hold paper data only.
            DB::statement("ALTER TABLE simulation_runs ADD CONSTRAINT simulation_runs_paper_only CHECK (environment = 'paper')");
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION memeos_forbid_strategy_version_update() RETURNS trigger AS $$
                BEGIN
                    IF NEW.config IS DISTINCT FROM OLD.config OR NEW.config_hash IS DISTINCT FROM OLD.config_hash
                       OR NEW.universe IS DISTINCT FROM OLD.universe OR NEW.risk_limits IS DISTINCT FROM OLD.risk_limits
                       OR NEW.execution_profile IS DISTINCT FROM OLD.execution_profile OR NEW.version <> OLD.version THEN
                        RAISE EXCEPTION 'strategy_versions are immutable; create a new version';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER strategy_versions_immutable BEFORE UPDATE ON strategy_versions
                    FOR EACH ROW EXECUTE FUNCTION memeos_forbid_strategy_version_update();
            SQL);
        }
    }

    public function down(): void
    {
        foreach (['paper_fills', 'paper_orders', 'simulation_runs', 'strategy_versions', 'strategies'] as $table) {
            Schema::dropIfExists($table);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS memeos_forbid_strategy_version_update()');
        }
    }
};
