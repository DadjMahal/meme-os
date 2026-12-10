<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * D-010 (ADR-0019): one writer per table group, enforced by PostgreSQL itself.
 *
 * The assertions read the catalogue (`has_table_privilege`), which is exactly what the server enforces on a
 * write: no test data is created, and the result cannot drift from the real grants.
 */
final class MarketRolesTest extends TestCase
{
    /** @return array<string, bool> */
    private function privileges(string $role, string $table): array
    {
        $row = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as sel,
                    has_table_privilege(?, ?, ?) as ins,
                    has_table_privilege(?, ?, ?) as upd',
            [$role, $table, 'SELECT', $role, $table, 'INSERT', $role, $table, 'UPDATE'],
        );

        return ['select' => (bool) $row->sel, 'insert' => (bool) $row->ins, 'update' => (bool) $row->upd];
    }

    public function test_the_roles_exist(): void
    {
        foreach (['memeos_ingest', 'memeos_research', 'memeos_sim'] as $role) {
            $count = (int) (DB::selectOne('select count(*) as c from pg_roles where rolname = ?', [$role])->c ?? 0);
            $this->assertSame(1, $count, "role {$role} must exist after the migration");
        }
    }

    public function test_the_ingestor_may_write_market_events(): void
    {
        $p = $this->privileges('memeos_ingest', 'market_events');

        $this->assertTrue($p['insert'], 'the ingestor is the writer of market_events');
        $this->assertTrue($p['update'], 'a revision updates the row it supersedes');
        $this->assertTrue($p['select']);
    }

    public function test_the_research_role_reads_market_events_but_never_writes_them(): void
    {
        $p = $this->privileges('memeos_research', 'market_events');

        $this->assertTrue($p['select'], 'analytics reads the market');
        $this->assertFalse($p['insert'], 'a research worker writing a market row is exactly the mistake ADR-0019 forbids');
        $this->assertFalse($p['update']);
    }

    public function test_the_simulation_role_never_writes_market_events(): void
    {
        $p = $this->privileges('memeos_sim', 'market_events');

        $this->assertFalse($p['insert']);
        $this->assertFalse($p['update']);
    }
}
