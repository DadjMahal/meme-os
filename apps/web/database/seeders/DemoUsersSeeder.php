<?php

namespace Database\Seeders;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Task W-003: exactly one demo account per role, password from MEMEOS_DEMO_PASSWORD.
 *
 * Hard guards:
 *  - refuses to run outside local/testing, so demo passwords can never reach a real environment;
 *  - refuses to run without MEMEOS_DEMO_PASSWORD (no silent default like "password");
 *  - idempotent: re-running updates the password/role of the same e-mail instead of duplicating users.
 */
final class DemoUsersSeeder extends Seeder
{
    /** @var array<string,string> e-mail local-part => role */
    private const ACCOUNTS = [
        'viewer' => 'viewer',
        'analyst' => 'analyst',
        'strategy' => 'strategy_editor',
        'operator' => 'operator',
        'administrator' => 'administrator',
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoUsersSeeder refuses to run in "' . app()->environment() . '" — demo accounts exist for local/testing only.');
        }

        $password = (string) env('MEMEOS_DEMO_PASSWORD', '');
        if ($password === '') {
            throw new RuntimeException('MEMEOS_DEMO_PASSWORD is not set — refusing to create demo accounts without an explicit password.');
        }

        $hash = Hash::make($password);
        foreach (self::ACCOUNTS as $localPart => $role) {
            $email = $localPart . '@memeos.local';
            $user = User::query()->firstOrNew(['email' => $email]);
            $user->name = ucfirst($role) . ' (demo)';
            $user->password = $hash;
            $user->role = $role;
            $user->email_verified_at ??= now();
            $user->save();

            $this->command?->line(sprintf('  %-22s %-16s role=%s', $email, 'demo user', $role));
        }

        // Role enum values are the only roles the Gate mapping understands (spec 15.3).
        $known = array_map(static fn (Role $r): string => $r->value, Role::cases());
        foreach (self::ACCOUNTS as $role) {
            if (! in_array($role, $known, true)) {
                throw new RuntimeException("Seeder produced the unknown role {$role}");
            }
        }
    }
}
