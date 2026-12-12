<?php

namespace Pterodactyl\Dacatz\Providers;

use Illuminate\Routing\Router;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;
use Illuminate\Console\Scheduling\Schedule;
use Pterodactyl\Dacatz\Console\BoxMonitorCommand;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Pterodactyl\Dacatz\Power\StartGuard;
use Pterodactyl\Dacatz\BoxGuard\BoxGuard;
use Pterodactyl\Dacatz\BoxGuard\NodeCapacity;
use Pterodactyl\Dacatz\BoxGuard\BoxGuardSettings;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Dacatz\Power\GuardedWingsPowerRepository;
use Pterodactyl\Dacatz\Power\GuardedElytraPowerRepository;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository as ElytraPower;
use Pterodactyl\Dacatz\Http\Middleware\RequireExtension;
use Pterodactyl\Http\Middleware\AdminAuthenticate;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;

/**
 * Wires up the Da Catz additions kept under app/Dacatz, so merging upstream
 * Hydrodactyl only ever touches a few hook points.
 */
class DacatzServiceProvider extends ServiceProvider
{
    private const COMMANDS = [
        BoxMonitorCommand::class,
        \Pterodactyl\Dacatz\Console\AutoOptimizeCommand::class,
        \Pterodactyl\Dacatz\Console\AutoSleepCommand::class,
    ];

    public function register(): void
    {
        $this->app->scoped(ExtensionManager::class);
        $this->app->scoped(ServerStates::class);
        $this->app->scoped(PlanLimiter::class);
        $this->app->scoped(StartGuard::class);
        $this->app->scoped(BoxGuardSettings::class);
        $this->app->scoped(NodeCapacity::class);
        $this->app->scoped(BoxGuard::class);
        $this->app->scoped(\Pterodactyl\Dacatz\Cord\CordSettings::class);
        $this->app->scoped(\Pterodactyl\Dacatz\Optimize\OptimizeSettings::class);
        $this->app->scoped(\Pterodactyl\Dacatz\Sleep\SleepSettings::class);
        $this->app->scoped(\Pterodactyl\Dacatz\Doorbell\DoorbellSettings::class);
        $this->app->scoped(\Pterodactyl\Dacatz\Doorbell\DoorbellRelease::class);
        $this->app->resolving(StartGuard::class, function (StartGuard $guard, $app) {
            $guard->extend($app->make(BoxGuard::class));
            // Last: only once every other check said yes, free the port the doorbell holds.
            $guard->extend($app->make(\Pterodactyl\Dacatz\Doorbell\DoorbellRelease::class));
            $guard->listen(fn (Server $server, string $signal) => $app->make(AutoOptimizer::class)->signalSent($server, $signal));
            // Any start through the panel wakes a sleeping server.
            $guard->listen(function (Server $server, string $signal) {
                if ($signal === 'start' || $signal === 'restart') {
                    \Pterodactyl\Dacatz\Models\SleepServer::query()->where('server_id', $server->id)->where('sleeping', true)
                        ->update(['sleeping' => false, 'woke_at' => now(), 'empty_since' => null]);
                }
            });
        });

        // Every power action passes the start checks (plan limits, box guard).
        $this->app->bind(WingsPower::class, GuardedWingsPowerRepository::class);
        $this->app->bind(ElytraPower::class, GuardedElytraPowerRepository::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('extension', RequireExtension::class);

        if ($this->app->runningInConsole()) {
            $this->commands(self::COMMANDS);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // Each command returns straight away when its extension is off.
            $schedule->command(BoxMonitorCommand::class)->everyMinute()->withoutOverlapping();
            $schedule->command(\Pterodactyl\Dacatz\Console\AutoOptimizeCommand::class)->everyMinute()->withoutOverlapping();
            $schedule->command(\Pterodactyl\Dacatz\Console\AutoSleepCommand::class)->everyMinute()->withoutOverlapping();
        });

        // Auto-optimize new servers once their install finishes.
        Server::created(function (Server $server) {
            try {
                $this->app->make(AutoOptimizer::class)->serverCreated($server);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        $this->loadViewsFrom(resource_path('views/dacatz'), 'dacatz');

        // Registered during boot (not in a booted callback) so Laravel's route
        // name lookup refresh, which runs once everything has booted, sees them.
        if (!$this->app->routesAreCached()) {
            Route::middleware(['web', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class])
                ->prefix('/admin/dacatz')
                ->group(base_path('routes/dacatz/admin.php'));

            // Signed links (Wisard's "Wake it"); no login needed, the signature is the key.
            // Under /auth because the frontend's catch-all route skips that prefix.
            Route::middleware(['web'])
                ->prefix('/auth/dacatz')
                ->group(base_path('routes/dacatz/web.php'));

            // Node API for the doorbell daemon (its own per-node token, not Wings').
            Route::middleware(['throttle:120,1', \Illuminate\Routing\Middleware\SubstituteBindings::class, \Pterodactyl\Dacatz\Http\Middleware\DoorbellAuthenticate::class])
                ->prefix('/api/remote/dacatz/doorbell')
                ->group(base_path('routes/dacatz/remote.php'));

            Route::middleware(['api', RequireTwoFactorAuthentication::class, 'client-api', 'throttle:api.client'])
                ->prefix('/api/client')
                ->scopeBindings()
                ->group(base_path('routes/dacatz/client.php'));
        }
    }
}
