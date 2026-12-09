<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use App\Domain\Identity\Role;

/**
 * R-041: the Operations screen can pause and start the market feed. The endpoint writes the control file the
 * ingestor watches, requires `operations.manage` and leaves an audit trail.
 */
final class IngestorControlTest extends TestCase
{
    use RefreshDatabase;

    private string $control;

    protected function setUp(): void
    {
        parent::setUp();
        $this->control = sys_get_temp_dir() . '/memeos-ingestor-control-' . getmypid() . '.json';
        @unlink($this->control);
        config(['memeos.ingestor_control_path' => $this->control]);
    }

    protected function tearDown(): void
    {
        @unlink($this->control);
        parent::tearDown();
    }

    private function user(Role $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    public function test_an_operator_pauses_the_feed_and_the_file_says_so(): void
    {
        $this->actingAs($this->user(Role::Operator))
            ->postJson('/api/v1/ops/ingestor', ['paused' => true])
            ->assertOk()
            ->assertJsonPath('data.paused', true);

        $this->assertFileExists($this->control);
        $written = json_decode((string) file_get_contents($this->control), true);
        $this->assertTrue($written['paused']);
    }

    public function test_the_change_is_audited(): void
    {
        $this->actingAs($this->user(Role::Operator))
            ->postJson('/api/v1/ops/ingestor', ['paused' => true])
            ->assertOk();

        $this->assertDatabaseHas('audit_events', ['action' => 'ingestor.feed.changed', 'entity_type' => 'system_flag']);
    }

    public function test_an_analyst_may_not_touch_the_feed(): void
    {
        $this->actingAs($this->user(Role::Analyst))
            ->postJson('/api/v1/ops/ingestor', ['paused' => true])
            ->assertStatus(403);

        $this->assertFileDoesNotExist($this->control);
    }

    public function test_resume_writes_false(): void
    {
        file_put_contents($this->control, json_encode(['paused' => true]));

        $this->actingAs($this->user(Role::Operator))
            ->postJson('/api/v1/ops/ingestor', ['paused' => false])
            ->assertOk();

        $written = json_decode((string) file_get_contents($this->control), true);
        $this->assertFalse($written['paused']);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'ingestor.feed.changed')->count());
    }
}
