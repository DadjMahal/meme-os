<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 | Sprint 04 — W-201 (ADR-0029): one click into the local demo. The route exists only where demo
 | accounts exist; every click is audited; an unknown role is a validation error, not a 500.
 */
class DemoLoginTest extends TestCase
{
    use RefreshDatabase;

    private function seedDemo(): void
    {
        $this->seed(DemoUsersSeeder::class);
    }

    public function test_every_demo_role_enters_the_shell_in_one_request(): void
    {
        $this->seedDemo();

        $expected = [
            'viewer' => 'viewer@memeos.local',
            'analyst' => 'analyst@memeos.local',
            'strategy' => 'strategy@memeos.local',
            'operator' => 'operator@memeos.local',
            'administrator' => 'administrator@memeos.local',
        ];

        foreach ($expected as $role => $email) {
            $this->post('/logout');

            $this->post('/demo-login', ['role' => $role])->assertRedirect('/os');

            $this->assertAuthenticated();
            $this->assertSame($email, auth()->user()->email, "demo login role {$role}: got ".(auth()->user()->email ?? 'guest'));
        }
    }

    public function test_an_unknown_role_is_rejected_with_422_and_nothing_is_signed_in(): void
    {
        $this->seedDemo();

        $this->postJson('/demo-login', ['role' => 'root'])->assertStatus(422);

        $this->assertGuest();
    }

    public function test_every_demo_login_writes_an_audit_row(): void
    {
        $this->seedDemo();

        $this->post('/demo-login', ['role' => 'analyst'])->assertRedirect('/os');

        $row = DB::table('audit_events')->where('action', 'auth.demo_login')->first();
        $this->assertNotNull($row, 'the demo login must be audited');
        $this->assertSame((string) User::query()->where('email', 'analyst@memeos.local')->value('id'), (string) $row->actor_id);
        $this->assertSame('analyst', $row->actor_role);
        $this->assertStringContainsString('analyst@memeos.local', (string) $row->after);
    }

    public function test_the_door_is_closed_when_the_flag_is_off(): void
    {
        $this->seedDemo();
        config(['memeos.demo_login' => false]);

        $this->post('/demo-login', ['role' => 'administrator'])->assertNotFound();

        $this->assertGuest();
    }

    public function test_the_door_is_closed_outside_local_and_testing(): void
    {
        $this->seedDemo();
        // Changing the environment makes the framework believe it is not a test run, so CSRF comes back.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->app['env'] = 'production';

        $this->post('/demo-login', ['role' => 'administrator'])->assertNotFound();

        $this->assertGuest();
    }
}
