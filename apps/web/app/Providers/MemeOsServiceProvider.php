<?php

declare(strict_types=1);


namespace App\Providers;

use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\AI\Contracts\RouteRepository;
use App\Domain\AI\Contracts\SecretResolver;
use App\Domain\AI\Contracts\UsageRecorder;
use App\Domain\AI\Support\DatabaseAdapterFactory;
use App\Domain\AI\Support\DatabaseRouteRepository;
use App\Domain\AI\Support\DatabaseUsageRecorder;
use App\Domain\AI\Support\EnvSecretResolver;
use App\Domain\Analytics\JobCatalog;
use App\Domain\Identity\Role;
use App\Domain\Risk\ExecutionGate;
use App\Domain\Shared\Bus\BusTransport;
use App\Domain\Shared\Bus\LogBusTransport;
use App\Domain\Shared\Bus\NatsBusTransport;
use App\Domain\Shared\RequestContext;
use App\Domain\Ui\ResourceRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/** Register in bootstrap/providers.php (task W-001). */
final class MemeOsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(RequestContext::class);

        // Registries that live in /contracts (ADR-0009, ADR-0010): one instance per process, read-only.
        $this->app->singleton(ResourceRegistry::class, static fn (): ResourceRegistry => new ResourceRegistry((string) config('memeos.contracts_path')));
        $this->app->singleton(JobCatalog::class, static fn (): JobCatalog => new JobCatalog((string) config('memeos.contracts_path')));

        $this->app->singleton(ExecutionGate::class, static fn (): ExecutionGate => new ExecutionGate(
            liveExecutionEnabled: config('memeos.live_execution.enabled') === true,
        ));

        $this->app->bind(BusTransport::class, static function (): BusTransport {
            return match (config('memeos.bus.transport')) {
                'log' => new LogBusTransport(),
                // Task W-004: publish to JetStream and wait for the ack (the relay retries on failure).
                'nats' => new NatsBusTransport(
                    url: (string) config('memeos.bus.nats_url'),
                    // How long the relay waits for the JetStream ack before treating the publish as failed.
                    timeoutSeconds: (float) env('NATS_ACK_TIMEOUT_S', 2.0),
                    clientName: (string) config('memeos.bus.producer'),
                ),
                default => throw new RuntimeException('Unsupported MEMEOS_BUS_TRANSPORT.'),
            };
        });

        $this->app->bind(SecretResolver::class, static function (): SecretResolver {
            return match (config('memeos.ai.secret_resolver')) {
                'env' => new EnvSecretResolver(),
                default => throw new RuntimeException('Unsupported MEMEOS_SECRET_RESOLVER.'),
            };
        });

        // A-010: the AI plane had no bindings at all, so `TaskRouter` could not run one call. These three are the
        // minimum: where a route comes from, which adapter answers it, and where the metadata goes.
        $this->app->bind(RouteRepository::class, static fn () => new DatabaseRouteRepository());
        $this->app->bind(UsageRecorder::class, static fn () => new DatabaseUsageRecorder());
        $this->app->singleton(AdapterFactory::class, static fn ($app): AdapterFactory => new DatabaseAdapterFactory(
            $app->make(SecretResolver::class),
        ));
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('routes/api_v1.php'));
        Route::middleware('web')->group(base_path('routes/web_memeos.php'));

        // Continuous analytics heartbeat (ADR-0010). The `scheduler` container runs `php artisan schedule:work`.
        if (config('memeos.analytics.tick_enabled') === true) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('analytics:tick')->everyMinute()->withoutOverlapping(5)->runInBackground();
                // Task W-006: the heartbeat rule is "older than 30 s = down", so the scheduler reports itself
                // far more often than once a minute. web/horizon/bus-* report from their own containers.
                $schedule->command('heartbeat:tick scheduler')->everyTenSeconds();
            });
        }

        $atLeast = static fn (Role $min): callable => static fn ($user): bool
            => (Role::tryFrom((string) ($user->role ?? '')) ?? Role::Viewer)->atLeast($min);

        // Abilities (spec 15.3). Keep this list the single place where role -> ability is decided.
        Gate::define('simulations.view', $atLeast(Role::Viewer));
        Gate::define('simulations.create', $atLeast(Role::Analyst));
        Gate::define('strategies.edit', $atLeast(Role::StrategyEditor));
        Gate::define('operations.manage', $atLeast(Role::Operator));
        Gate::define('ai.manage', $atLeast(Role::Administrator));
        // Requires the code-level flag as well; false for the whole MVP.
        Gate::define('live.approve', static fn ($user): bool => config('memeos.live_execution.enabled') === true
            && (Role::tryFrom((string) ($user->role ?? '')) ?? Role::Viewer) === Role::Administrator);
    }
}
