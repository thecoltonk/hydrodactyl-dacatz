<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Mockery;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Setting;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\Power\StartGuard;
use Pterodactyl\Dacatz\Sleep\SleepMonitor;
use Pterodactyl\Dacatz\Sleep\PlayerCounter;
use Pterodactyl\Dacatz\Sleep\SleepSettings;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Jobs\Discord\SendDiscordMessage;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;

class SleepTest extends DacatzTestCase
{
    private FakeServerFiles $files;

    private FakeServerStates $states;

    /** @var array<int, int|null> server id => players online */
    public array $online = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::PLANS, true);
        $this->setExtension(Feature::AUTO_SLEEP, true);
        $this->states = $this->fakeStates();
        $this->files = new FakeServerFiles();
        $this->app->instance(ServerFiles::class, $this->files);

        $test = $this;
        $this->app->instance(PlayerCounter::class, new class($test) extends PlayerCounter {
            public function __construct(private SleepTest $test)
            {
            }

            public function supports(Server $server): bool
            {
                return true;
            }

            public function online(Server $server): ?int
            {
                return array_key_exists($server->id, $this->test->online) ? $this->test->online[$server->id] : 0;
            }
        });
        foreach ([SleepMonitor::class, \Pterodactyl\Dacatz\Sleep\SleepPolicy::class] as $class) {
            $this->app->forgetInstance($class);
        }
        $this->travelTo(now()->startOfMinute());
    }

    protected function tearDown(): void
    {
        Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        SleepServer::query()->delete();
        Cache::flush();
        Mockery::close();

        parent::tearDown();
    }

    private function setState(Server $server, string $state, int $uptimeMs = 600_000): void
    {
        $this->states->states[$server->id] = $state;
        $this->states->nodes[$server->node_id][$server->uuid] = ['state' => $state, 'uptime' => $uptimeMs, 'memory_bytes' => 0, 'memory_limit_bytes' => 0, 'cpu_absolute' => 0.0, 'disk_bytes' => 0];
    }

    private function sweep(): void
    {
        $this->artisan('dacatz:auto-sleep')->assertSuccessful();
    }

    private function row(Server $server): ?SleepServer
    {
        return SleepServer::query()->where('server_id', $server->id)->first();
    }

    /** @return array{User, Server} */
    private function planServer(int $sleepMinutes = 20, array $plan = []): array
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], '1.21.1', ['memory' => 2048, 'cpu' => 100]);
        $this->givePlan($user, ['sleep_minutes' => $sleepMinutes] + $plan);

        return [$user, $server];
    }

    public function testEmptyServerSleepsAfterThePlanTimeAndOwnerIsTold(): void
    {
        [$user, $server] = $this->planServer(20);
        $user->forceFill(['discord_id' => '123456789012345678'])->save();
        Bus::fake([SendDiscordMessage::class]);
        config(['hydrodactyl.discord.enabled' => true, 'hydrodactyl.discord.bot_token' => str_repeat('x', 60), 'hydrodactyl.discord.channel_id' => '123456789012345678']);
        $this->setExtension(Feature::WISARD, true);
        $this->setState($server, 'running');

        $this->sweep();
        $this->assertNotNull($this->row($server)?->empty_since);

        $this->travel(19)->minutes();
        $this->sweep();
        $this->assertSame([], $this->files->signals);

        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(['stop'], $this->files->signals);
        $row = $this->row($server);
        $this->assertTrue($row->sleeping);
        $this->assertNull($row->empty_since);
        $this->assertDatabaseHas('activity_logs', ['event' => 'server:sleep.slept']);
        Bus::assertDispatchedTimes(SendDiscordMessage::class, 1);
    }

    public function testPlayersOrAnUnknownCountResetTheTimer(): void
    {
        [, $server] = $this->planServer(10);
        $this->setState($server, 'running');

        $this->sweep();
        $this->travel(8)->minutes();
        $this->online[$server->id] = 2;
        $this->sweep();
        $this->assertNull($this->row($server)->empty_since);

        $this->online[$server->id] = 0;
        $this->sweep();
        $this->travel(8)->minutes();
        $this->online[$server->id] = null; // query failed
        $this->sweep();
        $this->assertNull($this->row($server)->empty_since);

        $this->travel(30)->minutes();
        $this->sweep();
        $this->assertSame([], $this->files->signals);
    }

    public function testJustStartedAndOfflineServersAreLeftAlone(): void
    {
        [, $server] = $this->planServer(5);

        $this->setState($server, 'running', 30_000);
        $this->sweep();
        $this->assertNull($this->row($server));

        $this->setState($server, 'offline');
        $this->travel(10)->minutes();
        $this->sweep();
        $this->assertSame([], $this->files->signals);
    }

    public function testServerChoiceBeatsThePlan(): void
    {
        [$user, $server] = $this->planServer(5);
        $this->setState($server, 'running');

        $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/sleep", ['mode' => 'off'])
            ->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('mode', 'off');
        $this->sweep();
        $this->travel(60)->minutes();
        $this->sweep();
        $this->assertSame([], $this->files->signals);

        // No plan default: opting in uses the server's own minutes (never below the admin minimum).
        [$other, $optIn] = $this->minecraftServer();
        $this->setState($optIn, 'running');
        $this->actingAs($other)->putJson("/api/client/servers/{$optIn->uuid}/dacatz/sleep", ['mode' => 'on', 'minutes' => 2])
            ->assertStatus(422);
        $this->actingAs($other)->putJson("/api/client/servers/{$optIn->uuid}/dacatz/sleep", ['mode' => 'on', 'minutes' => 15])
            ->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('minutes', 15)->assertJsonPath('source', 'server');
        $this->sweep();
        $this->travel(16)->minutes();
        $this->sweep();
        $this->assertSame(['stop'], $this->files->signals);
    }

    public function testSleepingServersFreeConcurrentQuotaAndWakeOnStart(): void
    {
        [$user, $first] = $this->planServer(10, ['memory' => 2048, 'cpu' => 100, 'limit_mode' => 'concurrent']);
        $second = $this->createServerModel(['owner_id' => $user->id, 'memory' => 2048, 'cpu' => 100]);
        $limiter = $this->app->make(\Pterodactyl\Dacatz\Plans\PlanLimiter::class);

        $this->setState($first, 'running');
        try {
            $limiter->assertStart($second);
            $this->fail('A full concurrent plan should refuse the second start.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->sweep();
        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertTrue($this->row($first)->sleeping);

        // Asleep = stopped: the plan has room again.
        $this->setState($first, 'offline');
        $limiter->assertStart($second);

        $this->app->make(StartGuard::class)->afterSignal($first, 'start');
        $this->assertFalse($this->row($first)->sleeping);
    }

    public function testWakeLinkStartsTheServer(): void
    {
        [, $server] = $this->planServer();
        SleepServer::query()->create(['server_id' => $server->id, 'sleeping' => true, 'slept_at' => now()]);
        $power = Mockery::mock(WingsPower::class);
        $power->expects('setServer')->andReturnSelf();
        $power->expects('send')->with('start');
        $this->app->instance(WingsPower::class, $power);
        $this->app->instance(\Pterodactyl\Repositories\Elytra\DaemonPowerRepository::class, $power);

        $url = SleepMonitor::wakeUrl($server);
        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->assertStringContainsString('/auth/dacatz/wake/', $url);
        $this->get($url)->assertOk()->assertSee('Wake it')->assertSee($server->name);

        $this->withoutMiddleware(\Pterodactyl\Http\Middleware\VerifyCsrfToken::class)->post($url)->assertOk()->assertSee('Waking up');
        $this->assertFalse($this->row($server)->sleeping);
    }

    public function testApiAccessAndAdminPages(): void
    {
        [$user, $server] = $this->planServer(25);
        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/sleep")->assertOk()
            ->assertJsonPath('enabled', true)->assertJsonPath('minutes', 25)->assertJsonPath('source', 'plan')->assertJsonPath('mode', 'plan');

        $subuser = User::factory()->create();
        \Pterodactyl\Models\Subuser::query()->create(['user_id' => $subuser->id, 'server_id' => $server->id, 'permissions' => ['control.console']]);
        $this->actingAs($subuser)->getJson("/api/client/servers/{$server->uuid}/dacatz/sleep")->assertNotFound();

        $this->setExtension(Feature::AUTO_SLEEP, false);
        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/sleep")->assertNotFound();
    }

    public function testAdminPagesAndPlanDefault(): void
    {
        [$user] = $this->planServer(25);
        $admin = User::factory()->create(['root_admin' => true]);
        $this->actingAs($admin, 'web')->get('/admin/dacatz/sleep')->assertOk()->assertSee($user->username);
        $this->actingAs($admin, 'web')->patch('/admin/dacatz/sleep', ['default_minutes' => 45, 'min_minutes' => 10, 'notify_owner' => '0'])
            ->assertRedirect('/admin/dacatz/sleep');
        $settings = $this->app->make(SleepSettings::class);
        $this->assertSame([45, 10, false], [$settings->defaultMinutes(), $settings->minMinutes(), $settings->notifyOwner()]);

        // Plan default is set on the user's page.
        $this->actingAs($admin, 'web')->get("/admin/users/view/{$user->id}")->assertOk()->assertSee('plan_sleep_minutes', false);
        $this->actingAs($admin, 'web')->patch("/admin/users/view/{$user->id}/plan", [
            'plan_enabled' => '1', 'plan_memory_gb' => 4, 'plan_cpu_cores' => 2, 'plan_disk_gb' => 20, 'plan_servers' => 0,
            'plan_limit_mode' => 'concurrent', 'plan_sleep_minutes' => 0,
        ])->assertRedirect();
        $this->assertNull(\Pterodactyl\Models\UserPlan::query()->where('user_id', $user->id)->value('sleep_minutes'));
    }
}
