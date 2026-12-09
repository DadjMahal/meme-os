<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D-010 (ADR-0019): the database roles that keep one writer per table group.
 *
 * `market_events` already exists from Sprint 01 and is deliberately not recreated: an existing store is not
 * a migration, and a writer must adapt to it (that is what `store-writer` does). What is missing is the
 * permission model — a mistake such as the research worker writing a market row must fail in PostgreSQL.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> role => tables it may write */
    private array $writers = [
        'memeos_ingest' => ['market_events', 'market_pools', 'market_tokens'],
        'memeos_research' => ['an_metrics', 'an_scores', 'an_clusters', 'an_alerts', 'analysis_runs'],
        'memeos_sim' => ['paper_orders', 'paper_fills'],
    ];

    public function up(): void
    {
        // Radar and the rollups walk the event type over observation time.
        DB::statement('CREATE INDEX IF NOT EXISTS market_events_type_observed_idx ON market_events (event_type, observed_at)');

        foreach ($this->writers as $role => $tables) {
            $exists = (int) (DB::selectOne('select count(*) as c from pg_roles where rolname = ?', [$role])->c ?? 0) === 1;
            if (! $exists) {
                DB::statement("CREATE ROLE {$role} NOLOGIN");
            }

            DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
            DB::statement("GRANT SELECT ON ALL TABLES IN SCHEMA public TO {$role}");

            foreach ($tables as $table) {
                if ($this->tableExists($table)) {
                    DB::statement("GRANT INSERT, UPDATE ON {$table} TO {$role}");
                }
            }
        }
    }

    private function tableExists(string $table): bool
    {
        return (int) (DB::selectOne(
            'select count(*) as c from information_schema.tables where table_schema = current_schema() and table_name = ?',
            [$table]
        )->c ?? 0) === 1;
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS market_events_type_observed_idx');

        foreach (array_keys($this->writers) as $role) {
            DB::statement("DO $$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$role}') THEN EXECUTE 'DROP ROLE {$role}'; END IF; END $$");
        }
    }
};
