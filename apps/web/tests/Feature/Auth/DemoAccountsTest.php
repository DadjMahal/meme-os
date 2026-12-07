<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Role;
use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Task W-003: one demo account per role, login works for every role, /os is reachable for each of
 * them, a guest is sent to the login screen, and the seeder refuses to run in production.
 */
final class DemoAccountsTest extends TestCase
{
    use RefreshDatabase;

    private function seedDemo(): void
    {
        $this->seed(DemoUsersSeeder::class);
    }

    public function test_seeder_creates_exactly_one_account_per_role(): void
    {
        $this->seedDemo();

        $users = User::query()->orderBy('id')->get();
        $this->assertCount(count(Role::cases()), $users);

        foreach (Role::cases() as $role) {
            $this->assertSame(
                1,
                User::query()->where('role', $role->value)->count(),
                "expected exactly one {$role->value} account"
            );
        }
        $this->assertNotNull(User::query()->where('email', 'analyst@memeos.local')->first());
        $this->assertNotNull(User::query()->where('email', 'administrator@memeos.local')->first());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seedDemo();
        $this->seedDemo();

        $this->assertSame(count(Role::cases()), User::query()->count());
    }

    public function test_every_role_can_log_in_and_reaches_the_os_shell(): void
    {
        $this->seedDemo();
        $password = (string) env('MEMEOS_DEMO_PASSWORD');

        foreach (['viewer', 'analyst', 'strategy', 'operator', 'administrator'] as $localPart) {
            $email = $localPart . '@memeos.local';

            $this->post('/logout');

            $this->post('/login', ['email' => $email, 'password' => $password])->assertRedirect();
            $this->assertAuthenticated();

            $this->get('/dashboard')->assertRedirect('/os');
            $this->get('/os')->assertOk();
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/os')->assertRedirect('/login');
    }

    public function test_seeder_refuses_to_run_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->expectException(RuntimeException::class);
        (new DemoUsersSeeder())->run();
    }
}
