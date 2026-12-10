<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Block N (ADR-0018, ADR-0019): the tables the research worker writes and Laravel only reads.
 *
 * Four tables, one rule: a score is a row with a `score_version`, the components it was built from, and the
 * window it describes. Nothing here is computed on read — a page shows what the worker last wrote, or nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per (subject, metric, window): the numbers behind a ranking or a dossier.
        Schema::create('an_metrics', function (Blueprint $t): void {
            $t->id();
            $t->string('subject_type', 32);   // wallet|token|pool|cluster|system
            $t->string('subject_id', 96);
            $t->string('metric', 48);         // realized_pnl_quote|win_rate_bps|median_hold_s|trades|...
            $t->decimal('value', 40, 0)->nullable(); // NUMERIC(40,0), scaled integers only (ADR-0005)
            $t->string('scale', 24);          // quote_lamports|bps|seconds|count|ratio_1e6
            $t->bigInteger('window_start_s');
            $t->bigInteger('window_end_s');
            $t->jsonb('components')->nullable();
            $t->string('score_version', 32);
            $t->timestampTz('computed_at', 6)->useCurrent();
            $t->unique(['subject_type', 'subject_id', 'metric', 'window_start_s', 'window_end_s', 'score_version'], 'an_metrics_unique');
            $t->index(['subject_type', 'metric', 'computed_at']);
        });

        // A 0..100 score with its components; a component that could not be measured is null, never 0.
        Schema::create('an_scores', function (Blueprint $t): void {
            $t->id();
            $t->string('subject_type', 32);
            $t->string('subject_id', 96);
            $t->string('score', 48);          // safety|momentum|quality|copyability|confidence
            $t->unsignedSmallInteger('value')->nullable(); // 0..100, null = unknown
            $t->jsonb('components')->nullable();
            $t->jsonb('notes')->nullable();
            $t->string('score_version', 32);
            $t->timestampTz('computed_at', 6)->useCurrent();
            $t->unique(['subject_type', 'subject_id', 'score', 'score_version'], 'an_scores_unique');
            $t->index(['subject_type', 'score', 'value']);
        });

        // Connected components of the wallet graph (D-026).
        Schema::create('an_clusters', function (Blueprint $t): void {
            $t->id();
            $t->string('cluster_key', 96);    // stable id derived from its members
            $t->string('signal', 48);         // shared_funding|sync_buys|wash_loop
            $t->jsonb('wallets');
            $t->unsignedInteger('wallets_count');
            $t->unsignedSmallInteger('confidence')->nullable(); // 0..100
            $t->string('example_token_id', 96)->nullable();
            $t->string('score_version', 32);
            $t->timestampTz('computed_at', 6)->useCurrent();
            $t->unique(['cluster_key', 'signal', 'score_version'], 'an_clusters_unique');
            $t->index(['signal', 'wallets_count']);
        });

        // Rule firings (D-031). An alert is evidence, not a signal: it carries the numbers that fired it.
        Schema::create('an_alerts', function (Blueprint $t): void {
            $t->id();
            $t->string('rule_key', 48);
            $t->string('subject_type', 32);
            $t->string('subject_id', 96);
            $t->string('severity', 8);        // info|warn|bad
            $t->string('title', 200);
            $t->text('body')->nullable();
            $t->jsonb('facts')->nullable();
            $t->string('dedupe_key', 191)->unique();
            $t->string('score_version', 32);
            $t->timestampTz('fired_at', 6)->useCurrent();
            $t->index(['severity', 'fired_at']);
        });

        // ADR-0019: the research worker writes these tables and nothing else; everybody else only reads.
        foreach (['an_metrics', 'an_scores', 'an_clusters', 'an_alerts'] as $table) {
            $role = 'memeos_research';
            $exists = (int) (DB::selectOne('select count(*) as c from pg_roles where rolname = ?', [$role])->c ?? 0) === 1;
            if ($exists) {
                DB::statement("GRANT SELECT, INSERT, UPDATE ON {$table} TO {$role}");
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('an_alerts');
        Schema::dropIfExists('an_clusters');
        Schema::dropIfExists('an_scores');
        Schema::dropIfExists('an_metrics');
    }
};
