<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Shared\RequestContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Sprint 04 — W-201 (ADR-0029). One click into the local demo.
 *
 * The route is registered only when MEMEOS_DEMO_LOGIN=true and the environment is local/testing (see
 * routes/auth.php); this controller checks the same condition again at request time, so a route cache
 * built in one environment can never open a demo door in another.
 *
 * The roles are the five seeded demo accounts (`DemoUsersSeeder`), not the Role enum values: the
 * "strategy" account holds the `strategy_editor` role.
 */
final class DemoLoginController extends Controller
{
    /** @var array<int,string> demo account local-parts, in menu order */
    public const ROLES = ['viewer', 'analyst', 'strategy', 'operator', 'administrator'];

    /**
     * What the login screen offers when the demo door is open: the role, its button label and one
     * line about what that role can see. Kept here so the page renders server-provided data (F-200).
     *
     * @return array<int,array{role:string,label:string,sees:string}>
     */
    public static function roles(): array
    {
        return [
            ['role' => 'viewer', 'label' => 'Viewer', 'sees' => 'read-only: market, tokens, wallets'],
            ['role' => 'analyst', 'label' => 'Analyst', 'sees' => 'analytics, findings, paper runs'],
            ['role' => 'strategy', 'label' => 'Strategy editor', 'sees' => 'strategies, budget and strategy labs'],
            ['role' => 'operator', 'label' => 'Operator', 'sees' => 'ingest, bus, operations, alerts'],
            ['role' => 'administrator', 'label' => 'Administrator', 'sees' => 'everything, including AI control'],
        ];
    }

    public function store(Request $request, AuditLogger $audit, RequestContext $ctx): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(self::ROLES)],
        ]);

        $email = $validated['role'].'@memeos.local';
        $user = User::query()->where('email', $email)->first();

        // A missing demo account means the seed has not run; that is a local setup problem, not a 500.
        abort_if($user === null, 422, 'Demo account is not seeded: run php artisan db:seed.');

        Auth::login($user);
        $request->session()->regenerate();

        // The audit row must name the actor that was just signed in, not the guest the middleware saw.
        $ctx->actorId = (string) $user->id;
        $ctx->actorRole = (string) $user->role;
        $audit->record('auth.demo_login', 'user', (string) $user->id, null, [
            'email' => $user->email,
            'role' => $user->role,
            'environment' => app()->environment(),
        ]);

        // Always the shell: a demo click is not a "return to the page you wanted" flow.
        return redirect(route('memeos.home', absolute: false));
    }

    /**
     * The demo door exists only where demo accounts exist. `testing` is included because the test
     * suite boots with APP_ENV=testing; production, staging and any other environment answer 404.
     */
    public static function enabled(): bool
    {
        return (bool) config('memeos.demo_login')
            && app()->environment(['local', 'testing']);
    }
}
