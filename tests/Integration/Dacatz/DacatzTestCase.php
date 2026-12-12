<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

abstract class DacatzTestCase extends ClientApiIntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // The admin layout prints the request time; public/index.php defines this.
        if (!defined('LARAVEL_START')) {
            define('LARAVEL_START', microtime(true));
        }
    }

    protected function tearDown(): void
    {
        // Extension rows are seeded by the migration and outlive each test.
        foreach (Feature::keys() as $key) {
            $this->app->make(ExtensionManager::class)->save($key, false, 'everyone', []);
        }
        UserPlan::query()->delete();

        parent::tearDown();
    }

    protected function fakeStates(): FakeServerStates
    {
        $fake = new FakeServerStates();
        $this->app->instance(\Pterodactyl\Dacatz\Daemon\ServerStates::class, $fake);
        // Services resolved earlier keep the old instance; drop them.
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Plans\PlanLimiter::class);
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Power\StartGuard::class);

        return $fake;
    }

    /** @param int[] $plans */
    protected function setExtension(string $key, bool $enabled, string $scope = 'everyone', array $plans = []): void
    {
        $manager = $this->app->make(ExtensionManager::class);
        $manager->save($key, $enabled, $scope, $plans);
        $manager->flush();
    }

    protected function givePlan(User $user, array $attributes = []): UserPlan
    {
        return UserPlan::query()->create(array_merge([
            'user_id' => $user->id,
            'memory' => 16384,
            'cpu' => 400,
            'disk' => 102400,
            'servers' => 0,
        ], $attributes));
    }
}
