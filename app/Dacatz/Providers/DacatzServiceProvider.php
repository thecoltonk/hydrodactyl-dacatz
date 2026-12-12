<?php

namespace Pterodactyl\Dacatz\Providers;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Pterodactyl\Dacatz\Power\StartGuard;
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
    public function register(): void
    {
        $this->app->scoped(ExtensionManager::class);
        $this->app->scoped(ServerStates::class);
        $this->app->scoped(PlanLimiter::class);
        $this->app->scoped(StartGuard::class);

        // Every power action passes the start checks (plan limits, box guard).
        $this->app->bind(WingsPower::class, GuardedWingsPowerRepository::class);
        $this->app->bind(ElytraPower::class, GuardedElytraPowerRepository::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('extension', RequireExtension::class);

        $this->loadViewsFrom(resource_path('views/dacatz'), 'dacatz');

        // Registered during boot (not in a booted callback) so Laravel's route
        // name lookup refresh, which runs once everything has booted, sees them.
        if (!$this->app->routesAreCached()) {
            Route::middleware(['web', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class])
                ->prefix('/admin/dacatz')
                ->group(base_path('routes/dacatz/admin.php'));
        }
    }
}
