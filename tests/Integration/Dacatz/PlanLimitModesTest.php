<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Dacatz\Power\StartGuard;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Services\Servers\BuildModificationService;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PlanLimitModesTest extends DacatzTestCase
{
    private FakeServerStates $states;

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::PLANS, true);
        $this->states = $this->fakeStates();
    }

    /** @return array{0: User, 1: UserPlan, 2: Server[]} */
    private function concurrentUser(int $servers = 3): array
    {
        /** @var User $user */
        $user = User::factory()->create();
        $plan = $this->givePlan($user, ['memory' => 8192, 'cpu' => 400, 'disk' => 30720, 'servers' => 1, 'limit_mode' => UserPlan::MODE_CONCURRENT]);
        $list = [];
        for ($i = 0; $i < $servers; ++$i) {
            $list[] = $this->createServerModel(['owner_id' => $user->id, 'memory' => 4096, 'cpu' => 200, 'disk' => 5120]);
        }

        return [$user, $plan, $list];
    }

    private function limiter(): PlanLimiter
    {
        return $this->app->make(PlanLimiter::class);
    }

    public function testConcurrentCreateIgnoresServerCountAndRunningTotals(): void
    {
        [$user, $plan] = $this->concurrentUser(3);

        // 3 x 4 GB already exist on an 8 GB plan with "max 1 server": still fine.
        $this->limiter()->assertCreate($plan, $user, 8192, 400, 5120);
        $this->addToAssertionCount(1);
    }

    public function testConcurrentCreateRefusesOneServerBiggerThanThePlan(): void
    {
        [$user, $plan] = $this->concurrentUser(0);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('One server can use at most your whole plan');
        $this->limiter()->assertCreate($plan, $user, 9216, 100, 1024);
    }

    public function testDiskAlwaysCountsAllocated(): void
    {
        [$user, $plan] = $this->concurrentUser(5); // 25 GB of 30 GB allocated

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Not enough storage left in your plan');
        $this->limiter()->assertCreate($plan, $user, 1024, 100, 6144);
    }

    public function testConcurrentStartRefusedWhenRunningServersFillThePlan(): void
    {
        [$user, , $servers] = $this->concurrentUser(3);
        $this->states->running($servers[0], $servers[1]);

        $this->actingAs($user)
            ->postJson("/api/client/servers/wings/{$servers[2]->uuid}/power", ['signal' => 'start'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.detail', 'Stop something first: your running servers use 8 GB of your 8 GB RAM, and this server needs 4 GB to start it.');
    }

    public function testConcurrentStartAllowedWhenThereIsRoom(): void
    {
        [, , $servers] = $this->concurrentUser(3);
        $this->states->running($servers[0]);

        $this->app->make(StartGuard::class)->beforeSignal($servers[2], 'start');
        $this->addToAssertionCount(1);
    }

    public function testRestartOfRunningServerIsNotChecked(): void
    {
        [, , $servers] = $this->concurrentUser(3);
        $this->states->running(...$servers); // 12 GB running on an 8 GB plan

        $this->app->make(StartGuard::class)->beforeSignal($servers[2], 'restart');
        $this->addToAssertionCount(1);
    }

    public function testSleepingServersFreeQuota(): void
    {
        [, , $servers] = $this->concurrentUser(3);
        $this->states->running($servers[0], $servers[1]);
        $this->states->states[$servers[1]->id] = 'offline'; // stopped

        $this->app->make(StartGuard::class)->beforeSignal($servers[2], 'start');
        $this->addToAssertionCount(1);
    }

    /**
     * Found by tests/e2e: right after a server stopped, the short-lived state
     * cache still said "stopping" and the next start was refused. Start checks
     * now read fresh states from the node.
     */
    public function testStartChecksReadFreshStatesFromTheNode(): void
    {
        [, , $servers] = $this->concurrentUser(3);
        // The real state reader, with a stale cache entry and a daemon that says otherwise.
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Daemon\ServerStates::class);
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Plans\PlanLimiter::class);
        $this->app->forgetInstance(StartGuard::class);
        $this->app->offsetUnset(\Pterodactyl\Dacatz\Daemon\ServerStates::class);
        $this->app->singleton(\Pterodactyl\Dacatz\Daemon\ServerStates::class);
        $entry = fn (Server $server, string $state) => ['configuration' => ['uuid' => $server->uuid], 'state' => $state, 'utilization' => []];
        \Illuminate\Support\Facades\Cache::put('dacatz:node-states:' . $servers[0]->node_id, [
            $servers[0]->uuid => ['state' => 'stopping'] + array_fill_keys(['memory_bytes', 'memory_limit_bytes', 'disk_bytes', 'uptime'], 0) + ['cpu_absolute' => 0.0],
            $servers[1]->uuid => ['state' => 'running'] + array_fill_keys(['memory_bytes', 'memory_limit_bytes', 'disk_bytes', 'uptime'], 0) + ['cpu_absolute' => 0.0],
        ], 10);
        $daemon = \Mockery::mock(\Pterodactyl\Dacatz\Daemon\DaemonStatsRepository::class);
        $daemon->shouldReceive('setNode')->andReturnSelf();
        $daemon->shouldReceive('servers')->andReturn([$entry($servers[0], 'offline'), $entry($servers[1], 'running')]);
        $this->app->instance(\Pterodactyl\Dacatz\Daemon\DaemonStatsRepository::class, $daemon);

        // 4 GB running (not 8): the third server fits.
        $this->app->make(StartGuard::class)->beforeSignal($servers[2]->refresh(), 'start');
        $this->addToAssertionCount(1);
    }

    public function testAllocatedStartRefusedWhenServersExceedPlan(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $this->givePlan($user, ['memory' => 4096, 'cpu' => 400, 'disk' => 30720]);
        $a = $this->createServerModel(['owner_id' => $user->id, 'memory' => 4096, 'cpu' => 100, 'disk' => 1024]);
        $this->createServerModel(['owner_id' => $user->id, 'memory' => 2048, 'cpu' => 100, 'disk' => 1024]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Your servers have 6 GB RAM allocated but your plan has 4 GB');
        $this->app->make(StartGuard::class)->beforeSignal($a, 'start');
    }

    public function testNoChecksWhenPlansAreSwitchedOff(): void
    {
        [, , $servers] = $this->concurrentUser(3);
        $this->states->running($servers[0], $servers[1]);
        $this->setExtension(Feature::PLANS, false);

        $guard = $this->app->make(StartGuard::class);
        $guard->beforeSignal($servers[2], 'start');
        $this->assertFalse($guard->guards($servers[2]));
    }

    public function testWebsocketTokenLeavesOutStartWhenGuarded(): void
    {
        [, , $servers] = $this->concurrentUser(1);
        $guard = $this->app->make(StartGuard::class);

        $permissions = $guard->websocketPermissions($servers[0], ['*', 'admin.websocket.errors']);

        $this->assertNotContains('*', $permissions);
        $this->assertNotContains('control.start', $permissions);
        $this->assertNotContains('control.restart', $permissions);
        $this->assertContains('control.stop', $permissions);
        $this->assertContains('control.console', $permissions);
        $this->assertContains('admin.websocket.errors', $permissions);

        // Servers whose owner has no plan keep the full token.
        [, $plain] = $this->generateTestAccount();
        $this->assertSame(['*'], $guard->websocketPermissions($plain, ['*']));
    }

    public function testConcurrentResizeOfRunningServerNeedsRoom(): void
    {
        [$user, , $servers] = $this->concurrentUser(2);
        $this->states->running($servers[0], $servers[1]);

        $this->actingAs($user)
            ->patchJson("/api/client/servers/{$servers[1]->uuid}/quick-build", ['memory' => 5120, 'cpu' => 200, 'disk' => 5120])
            ->assertStatus(409);
    }

    public function testAdminsOwnServersStayInsideTheirPlan(): void
    {
        /** @var User $admin */
        $admin = User::factory()->create(['root_admin' => true]);
        $this->givePlan($admin, ['memory' => 4096, 'cpu' => 200, 'disk' => 10240]);
        $own = $this->createServerModel(['owner_id' => $admin->id, 'memory' => 2048, 'cpu' => 100, 'disk' => 2048]);
        [, $other] = $this->generateTestAccount();
        // Controllers are cached on the route, so mock before the first request.
        $builds = \Mockery::mock(BuildModificationService::class);
        $builds->expects('handle')->andReturn($other);
        $this->app->instance(BuildModificationService::class, $builds);

        $this->actingAs($admin)
            ->patchJson("/api/client/servers/$own->uuid/quick-build", ['memory' => 8192, 'cpu' => 100, 'disk' => 2048])
            ->assertStatus(422);

        // Someone else's server: admins resize freely.

        $this->actingAs($admin)
            ->patchJson("/api/client/servers/$other->uuid/quick-build", ['memory' => 65536, 'cpu' => 800, 'disk' => 2048])
            ->assertOk();
    }

    public function testPlanEndpointReportsModeAndRunningUsage(): void
    {
        [$user, , $servers] = $this->concurrentUser(2);
        $this->states->running($servers[0]);

        $this->actingAs($user)->getJson('/api/client/account/plan')
            ->assertOk()
            ->assertJsonPath('plan.mode', 'concurrent')
            ->assertJsonPath('running.memory', 4096)
            ->assertJsonPath('running.servers', 1);
    }

    public function testAdminSetsLimitMode(): void
    {
        /** @var User $admin */
        $admin = User::factory()->create(['root_admin' => true]);
        /** @var User $user */
        $user = User::factory()->create();

        $this->actingAs($admin)->patch("/admin/users/view/$user->id/plan", [
            'plan_enabled' => '1',
            'plan_memory_gb' => '12',
            'plan_cpu_cores' => '4',
            'plan_disk_gb' => '100',
            'plan_servers' => '0',
            'plan_limit_mode' => 'concurrent',
        ])->assertRedirect();

        $this->assertSame('concurrent', UserPlan::query()->where('user_id', $user->id)->value('limit_mode'));
    }
}
