<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Mockery;
use GuzzleHttp\Psr7\Response;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\UserPlan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\ResponseInterface;
use Pterodactyl\Dacatz\Power\StartGuard;
use Pterodactyl\Dacatz\Doorbell\Doorbell;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Models\DoorbellNode;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Doorbell\DoorbellInstall;
use Pterodactyl\Dacatz\Doorbell\DoorbellRelease;
use Pterodactyl\Dacatz\Doorbell\DoorbellSettings;
use Pterodactyl\Jobs\Discord\SendDiscordMessage;
use Illuminate\Http\Client\ConnectionException;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository as ElytraPower;

class DoorbellTest extends DacatzTestCase
{
    private FakeServerStates $states;

    /** @var string[] signals that reached the "daemon" */
    public array $sent = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::PLANS, true);
        $this->setExtension(Feature::AUTO_SLEEP, true);
        $this->setExtension(Feature::DOORBELL, true);
        $this->states = $this->fakeStates();
        foreach ([Doorbell::class, DoorbellRelease::class, DoorbellSettings::class] as $class) {
            $this->app->forgetInstance($class);
        }

        // Power actions run the real start checks, then "reach" the daemon.
        $test = $this;
        $power = new class($this->app, $test) extends WingsPower {
            public function __construct($app, private DoorbellTest $test)
            {
                parent::__construct($app);
            }

            public function send(string $action): ResponseInterface
            {
                $guard = app(StartGuard::class);
                $guard->beforeSignal($this->server, $action);
                $this->test->sent[] = $action;
                $guard->afterSignal($this->server, $action);

                return new Response(204);
            }
        };
        $this->app->bind(WingsPower::class, fn () => clone $power);
        $this->app->bind(ElytraPower::class, fn () => Mockery::mock(ElytraPower::class, function ($mock) use ($test) {
            $mock->allows('setServer')->andReturnUsing(function (Server $server) use ($mock) {
                $mock->server = $server;

                return $mock;
            });
            $mock->allows('send')->andReturnUsing(function (string $action) use ($mock, $test) {
                $guard = app(StartGuard::class);
                $guard->beforeSignal($mock->server, $action);
                $test->sent[] = $action;
                $guard->afterSignal($mock->server, $action);

                return new Response(204);
            });
        }));
    }

    protected function tearDown(): void
    {
        Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        SleepServer::query()->delete();
        DoorbellNode::query()->delete();
        Cache::flush();
        Mockery::close();

        parent::tearDown();
    }

    /** @return array{User, Server} */
    private function sleepingServer(array $row = [], array $plan = []): array
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], '1.21.1', ['memory' => 2048, 'cpu' => 100]);
        $this->givePlan($user, ['sleep_minutes' => 20] + $plan);
        SleepServer::query()->create(['server_id' => $server->id, 'sleeping' => true, 'slept_at' => now()] + $row);

        return [$user, $server->load('allocation', 'node')];
    }

    private function daemonToken(Server $server, ?int $apiPort = 8091): string
    {
        $token = DoorbellNode::reset($server->node);
        if ($apiPort !== null) {
            DoorbellNode::query()->where('node_id', $server->node_id)->update(['api_port' => $apiPort, 'api_scheme' => 'http']);
        }

        return $token;
    }

    private function poll(string $token, array $query = ['held' => 2, 'api_port' => 8091, 'scheme' => 'http', 'version' => 'test'])
    {
        return $this->withToken($token)->getJson('/api/remote/dacatz/doorbell/servers?' . http_build_query($query));
    }

    private function wake(string $token, Server $server, string $player = 'Alex')
    {
        return $this->withToken($token)->postJson('/api/remote/dacatz/doorbell/wake', ['uuid' => $server->uuid, 'player' => $player]);
    }

    private function row(Server $server): SleepServer
    {
        return SleepServer::query()->where('server_id', $server->id)->firstOrFail();
    }

    public function testPollListsOnlyAutoSleptServersWithWakeOnJoin(): void
    {
        [, $asleep] = $this->sleepingServer();
        [, $optedOut] = $this->sleepingServer(['wake_on_join' => false]);
        [$user] = $this->sleepingServer();
        $manual = $this->createServerModel(['owner_id' => $user->id, 'node_id' => $asleep->node_id]);
        SleepServer::query()->create(['server_id' => $manual->id, 'sleeping' => false]); // stopped by hand
        // Everything on one node for the poll.
        Server::query()->whereIn('id', [$optedOut->id])->update(['node_id' => $asleep->node_id]);

        $token = $this->daemonToken($asleep, null);
        $response = $this->poll($token)->assertOk();
        $this->assertSame([[
            'uuid' => $asleep->uuid,
            'ip' => (string) $asleep->allocation->ip,
            'port' => (int) $asleep->allocation->port,
            'motd' => DoorbellSettings::DEFAULT_MOTD,
            'slept_at' => (int) SleepServer::query()->where('server_id', $asleep->id)->firstOrFail()->slept_at?->getTimestamp(),
        ]], $response->json('servers'));
        $this->assertNotEmpty($response->json('release_key'));

        $daemon = DoorbellNode::query()->where('node_id', $asleep->node_id)->first();
        $this->assertSame([2, 8091, 'http', 'test'], [$daemon->ports_held, $daemon->api_port, $daemon->api_scheme, $daemon->version]);
        $this->assertTrue($daemon->online());
        $this->assertNotNull($this->row($asleep)->doorbell_listed_at);
        $this->assertNull($this->row($optedOut)->doorbell_listed_at);

        // Token is stored hashed, and a wrong or reset one is refused.
        $this->assertSame(hash('sha256', $token), $daemon->token_hash);
        $this->poll('dzdb_wrong')->assertUnauthorized();
        $this->poll('')->assertUnauthorized();
        $this->daemonToken($asleep);
        $this->poll($token)->assertUnauthorized();
    }

    public function testFeatureOffOrAutoSleepOffMeansAnEmptyList(): void
    {
        [, $server] = $this->sleepingServer();
        $token = $this->daemonToken($server);
        $this->assertCount(1, $this->poll($token)->json('servers'));

        $this->setExtension(Feature::DOORBELL, false);
        $this->poll($token)->assertOk()->assertJsonPath('servers', []);

        $this->setExtension(Feature::DOORBELL, true);
        $this->setExtension(Feature::AUTO_SLEEP, false);
        $this->poll($token)->assertOk()->assertJsonPath('servers', []);

        // Limited to some plans: other owners' servers aren't held.
        $this->setExtension(Feature::AUTO_SLEEP, true);
        $other = $this->givePlan(User::factory()->create());
        $this->setExtension(Feature::DOORBELL, true, 'plans', [$other->id]);
        $this->poll($token)->assertOk()->assertJsonPath('servers', []);
    }

    public function testJoinWakesTheServerAndTellsTheOwner(): void
    {
        [$user, $server] = $this->sleepingServer();
        $user->forceFill(['discord_id' => '123456789012345678'])->save();
        $this->app->make(DoorbellSettings::class)->save(['notify_owner' => true]);
        Bus::fake([SendDiscordMessage::class]);
        config(['hydrodactyl.discord.enabled' => true, 'hydrodactyl.discord.bot_token' => str_repeat('x', 60), 'hydrodactyl.discord.channel_id' => '123456789012345678']);
        $this->setExtension(Feature::WISARD, true);
        Http::fake();

        $token = $this->daemonToken($server);
        $this->poll($token);
        $this->wake($token, $server, 'Notch')->assertOk()->assertJson(['ok' => true, 'message' => Doorbell::WAKING]);

        $this->assertSame(['start'], $this->sent);
        $row = $this->row($server);
        $this->assertFalse($row->sleeping);
        $this->assertNotNull($row->last_join_wake_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'server:sleep.woken']);
        // The daemon already freed the port, so the panel didn't call /release.
        Http::assertNothingSent();
        Bus::assertDispatched(SendDiscordMessage::class, function (SendDiscordMessage $job) {
            return str_contains(json_encode((array) $job), 'woke up because');
        });

        // No longer asleep: not listed any more.
        $this->poll($token)->assertJsonPath('servers', []);

        // Bad input.
        $this->withToken($token)->postJson('/api/remote/dacatz/doorbell/wake', ['uuid' => $server->uuid, 'player' => 'not a name!'])->assertUnprocessable();
    }

    public function testRefusedStartBecomesTheKickMessage(): void
    {
        [$user, $server] = $this->sleepingServer([], ['memory' => 2048, 'cpu' => 100, 'limit_mode' => 'concurrent']);
        $running = $this->createServerModel(['owner_id' => $user->id, 'memory' => 2048, 'cpu' => 100]);
        $this->states->running($running);

        $token = $this->daemonToken($server);
        $response = $this->wake($token, $server)->assertOk()->assertJsonPath('ok', false);
        $this->assertNotEmpty($response->json('message'));
        $this->assertLessThanOrEqual(200, mb_strlen($response->json('message')));
        $this->assertSame([], $this->sent);
        $this->assertTrue($this->row($server)->sleeping);

        // Another node's server can't be woken with this node's token.
        [, $elsewhere] = $this->sleepingServer();
        if ($elsewhere->node_id !== $server->node_id) {
            $this->wake($token, $elsewhere)->assertOk()->assertJsonPath('ok', false);
        }
    }

    public function testCooldownAndAbusePause(): void
    {
        [, $server] = $this->sleepingServer();
        Bus::fake([SendDiscordMessage::class]);
        config(['hydrodactyl.discord.enabled' => true, 'hydrodactyl.discord.bot_token' => str_repeat('x', 60), 'hydrodactyl.discord.channel_id' => '123456789012345678']);
        $this->setExtension(Feature::WISARD, true);
        $token = $this->daemonToken($server);

        $this->wake($token, $server, 'Alex')->assertJsonPath('ok', true);
        // Nobody came; auto-sleep stopped it again a moment later.
        $this->row($server)->forceFill(['sleeping' => true])->save();
        $this->wake($token, $server, 'Alex')->assertJsonPath('ok', false);
        $this->assertSame(['start'], $this->sent);

        $this->travel(3)->minutes();
        $this->wake($token, $server, 'Bob')->assertJsonPath('ok', true);
        $this->row($server)->forceFill(['sleeping' => true])->save();
        $this->wake($token, $server, 'Bob');
        $this->wake($token, $server, 'Eve');
        $this->assertCount(5, $this->row($server)->join_attempts);
        Bus::assertNotDispatched(SendDiscordMessage::class);

        // The sixth attempt in 10 minutes pauses it for an hour and tells staff.
        $this->wake($token, $server, 'Eve')->assertJsonPath('ok', false);
        $row = $this->row($server);
        $this->assertTrue($row->doorbell_paused_until->isFuture());
        Bus::assertDispatched(SendDiscordMessage::class);
        $this->assertDatabaseHas('activity_logs', ['event' => 'server:sleep.doorbell-paused']);
        $this->poll($token)->assertJsonPath('servers', []);
        $this->wake($token, $server)->assertJsonPath('ok', false);

        $this->travel(61)->minutes();
        $this->assertCount(1, $this->poll($token)->json('servers'));
    }

    public function testPlayersShowingUpClearTheAttempts(): void
    {
        [, $server] = $this->sleepingServer(['join_attempts' => [['at' => now()->getTimestamp(), 'player' => 'Alex']]]);
        $this->row($server)->forceFill(['sleeping' => false])->save();
        $this->states->nodes[$server->node_id][$server->uuid] = ['state' => 'running', 'uptime' => 600_000, 'memory_bytes' => 0, 'memory_limit_bytes' => 0, 'cpu_absolute' => 0.0, 'disk_bytes' => 0];
        $this->app->instance(\Pterodactyl\Dacatz\Sleep\PlayerCounter::class, new class extends \Pterodactyl\Dacatz\Sleep\PlayerCounter {
            public function __construct()
            {
            }

            public function supports(Server $server): bool
            {
                return true;
            }

            public function online(Server $server): ?int
            {
                return 2;
            }
        });
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Sleep\SleepMonitor::class);
        $this->artisan('dacatz:auto-sleep')->assertSuccessful();
        $this->assertEmpty($this->row($server)->join_attempts);
    }

    public function testEveryStartFreesThePortFirst(): void
    {
        [$user, $server] = $this->sleepingServer();
        $token = $this->daemonToken($server);
        $this->poll($token); // the daemon now holds it
        $release = DoorbellNode::query()->where('node_id', $server->node_id)->first()->release_key;
        Http::fake(['*/release' => Http::response(['ok' => true, 'released' => true])]);

        // The console has to use the power endpoint for held servers (even without a plan).
        UserPlan::query()->where('user_id', $user->id)->delete();
        $this->sleepingServerRowKeepsListing($server);
        $guard = $this->app->make(StartGuard::class);
        $this->assertTrue($guard->guards($server));
        $this->assertNotContains('control.start', $guard->websocketPermissions($server, ['*']));

        // Panel Start button (client API power endpoint).
        $this->actingAs($user)->postJson("/api/client/servers/wings/{$server->uuid}/power", ['signal' => 'start'])->assertNoContent();
        $this->assertSame(['start'], $this->sent);
        Http::assertSent(function ($request) use ($server, $release) {
            return $request->url() === "http://{$server->node->fqdn}:8091/release"
                && $request->hasHeader('Authorization', 'Bearer ' . $release)
                && $request['uuid'] === $server->uuid;
        });
        $this->assertNull($this->row($server)->doorbell_listed_at);
        $this->assertFalse($this->app->make(DoorbellRelease::class)->guards($server));
    }

    private function sleepingServerRowKeepsListing(Server $server): void
    {
        // Without a plan the server needs its own auto-sleep choice to stay covered.
        $this->row($server)->forceFill(['enabled' => true])->save();
        $this->app->forgetInstance(\Pterodactyl\Dacatz\Plans\PlanLimiter::class);
        $this->app->forgetInstance(StartGuard::class);
    }

    public function testDaemonDownStillStarts(): void
    {
        [, $server] = $this->sleepingServer();
        $token = $this->daemonToken($server);
        $this->poll($token);
        Http::fake(fn () => throw new ConnectionException('connection refused'));

        app(WingsPower::class)->setServer($server)->send('start');
        $this->assertSame(['start'], $this->sent);
        Http::assertSentCount(0); // the fake threw before recording
    }

    public function testOwnerToggleAndPlanDefault(): void
    {
        [$user, $server] = $this->sleepingServer();
        $base = "/api/client/servers/{$server->uuid}/dacatz/sleep";
        $this->actingAs($user)->getJson($base)->assertOk()
            ->assertJsonPath('doorbell.wake_on_join', true)->assertJsonPath('doorbell.choice', null);

        $this->actingAs($user)->putJson($base, ['mode' => 'plan', 'wake_on_join' => false])->assertOk()
            ->assertJsonPath('doorbell.wake_on_join', false)->assertJsonPath('doorbell.choice', false);
        $this->assertFalse($this->row($server)->wake_on_join);

        // Leaving it out keeps the owner's choice.
        $this->actingAs($user)->putJson($base, ['mode' => 'on', 'minutes' => 30])->assertOk()->assertJsonPath('doorbell.wake_on_join', false);
        $this->actingAs($user)->putJson($base, ['mode' => 'on', 'wake_on_join' => null])->assertOk()->assertJsonPath('doorbell.choice', null);

        // Plan default, then admin default.
        UserPlan::query()->where('user_id', $user->id)->update(['wake_on_join' => false]);
        $this->actingAs($user)->getJson($base)->assertJsonPath('doorbell.wake_on_join', false);
        UserPlan::query()->where('user_id', $user->id)->update(['wake_on_join' => null]);
        $this->app->make(DoorbellSettings::class)->save(['default_on' => false]);
        $this->actingAs($user)->getJson($base)->assertJsonPath('doorbell.wake_on_join', false);

        $this->setExtension(Feature::DOORBELL, false);
        $this->actingAs($user)->getJson($base)->assertOk()->assertJsonPath('doorbell', null);
    }

    public function testAdminPagesTokenResetAndExtensionRule(): void
    {
        [$user, $server] = $this->sleepingServer();
        $admin = User::factory()->create(['root_admin' => true]);
        $this->actingAs($admin, 'web')->get('/admin/dacatz/sleep/doorbell')->assertOk()
            ->assertSee('Java Edition only')->assertSee($server->node->name)->assertSee('not installed');

        $response = $this->actingAs($admin, 'web')->post("/admin/dacatz/sleep/doorbell/nodes/{$server->node_id}/token")
            ->assertRedirect('/admin/dacatz/sleep/doorbell');
        $install = $response->getSession()->get('dacatz_doorbell_install');
        $this->assertStringContainsString('systemctl enable --now dacatz-doorbell', $install['command']);
        $this->assertStringContainsString('/api/remote/dacatz/doorbell/download/', $install['command']);
        preg_match('/"token": "(dzdb_[A-Za-z0-9]+)"/', $install['command'], $m);
        $this->assertNotEmpty($m[1] ?? null);
        $this->poll($m[1])->assertOk();
        $this->assertDatabaseMissing('dacatz_doorbell_nodes', ['token_hash' => $m[1]]);

        $this->actingAs($admin, 'web')->patch('/admin/dacatz/sleep/doorbell', ['motd' => 'Zzz… join to wake', 'api_port' => 9000, 'default_on' => '0', 'notify_owner' => '1'])
            ->assertRedirect('/admin/dacatz/sleep/doorbell');
        $settings = $this->app->make(DoorbellSettings::class);
        $this->assertSame(['Zzz… join to wake', 9000, false, true], [$settings->motd(), $settings->apiPort(), $settings->defaultOn(), $settings->notifyOwner()]);

        // Binary download (needs the node token).
        $this->withToken($m[1])->get('/api/remote/dacatz/doorbell/download/amd64')->assertNotFound();
        @mkdir(dirname(DoorbellInstall::binaryPath('amd64')), 0755, true);
        $created = !is_file(DoorbellInstall::binaryPath('amd64'));
        if ($created) {
            file_put_contents(DoorbellInstall::binaryPath('amd64'), "\x7fELF test");
        }
        try {
            $this->withToken($m[1])->get('/api/remote/dacatz/doorbell/download/amd64')->assertOk();
            $this->withToken('dzdb_nope')->get('/api/remote/dacatz/doorbell/download/amd64')->assertUnauthorized();
        } finally {
            if ($created) {
                unlink(DoorbellInstall::binaryPath('amd64'));
            }
        }

        // Doorbell can't be switched on without auto-sleep.
        $this->actingAs($admin, 'web')->patch('/admin/dacatz/extensions', ['extensions' => [
            'doorbell' => ['enabled' => '1', 'scope' => 'everyone'],
            'auto_sleep' => ['enabled' => '0', 'scope' => 'everyone'],
        ]])->assertRedirect();
        $manager = $this->app->make(\Pterodactyl\Dacatz\Extensions\ExtensionManager::class);
        $manager->flush();
        $this->assertFalse($manager->enabled(Feature::DOORBELL));
    }

    public function testPlanFormField(): void
    {
        [$user] = $this->sleepingServer();
        $admin = User::factory()->create(['root_admin' => true]);
        $this->actingAs($admin, 'web')->get("/admin/users/view/{$user->id}")->assertOk()->assertSee('plan_wake_on_join', false);
        $plan = ['plan_enabled' => '1', 'plan_memory_gb' => 4, 'plan_cpu_cores' => 2, 'plan_disk_gb' => 20, 'plan_servers' => 0, 'plan_limit_mode' => 'allocated'];
        $this->actingAs($admin, 'web')->patch("/admin/users/view/{$user->id}/plan", $plan + ['plan_wake_on_join' => '0'])->assertRedirect();
        $this->assertFalse(UserPlan::query()->where('user_id', $user->id)->first()->wake_on_join);
        $this->actingAs($admin, 'web')->patch("/admin/users/view/{$user->id}/plan", $plan + ['plan_wake_on_join' => ''])->assertRedirect();
        $this->assertNull(UserPlan::query()->where('user_id', $user->id)->first()->wake_on_join);
        // Not on the form (doorbell off): left alone.
        UserPlan::query()->where('user_id', $user->id)->update(['wake_on_join' => true]);
        $this->actingAs($admin, 'web')->patch("/admin/users/view/{$user->id}/plan", $plan)->assertRedirect();
        $this->assertTrue(UserPlan::query()->where('user_id', $user->id)->first()->wake_on_join);
    }
}
