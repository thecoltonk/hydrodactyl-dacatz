<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Setting;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Cord\CordSettings;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Extensions\Feature;

class CordTest extends DacatzTestCase
{
    private const TOKEN = 'MTIzNDU2Nzg5MDEyMzQ1Njc4.GabcDE.thisIsAFakeBotTokenForTestsOnly_0123456789abcd';

    private FakeServerFiles $files;

    private FakeServerStates $states;

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::CORD, true);
        $this->states = $this->fakeStates();
        $this->files = new FakeServerFiles();
        $this->app->instance(ServerFiles::class, $this->files);
        $this->app->make(CordSettings::class)->save(['bot_token' => self::TOKEN, 'channel_id' => '111111111111111111']);

        Http::fake([
            'api.modrinth.com/v2/project/sdlink/version*' => Http::response([
                [
                    'id' => 'betaFabric1',
                    'name' => 'SDLink 3.2.0 Fabric',
                    'version_type' => 'beta',
                    'files' => [['url' => 'https://cdn.modrinth.com/data/x/versions/b/sdlink-fabric-3.2.0.jar', 'filename' => 'sdlink-fabric-3.2.0.jar', 'primary' => true]],
                ],
                [
                    'id' => 'universal31',
                    'name' => 'SDLink 3.1.0 Universal',
                    'version_type' => 'release',
                    'files' => [
                        ['url' => 'https://cdn.modrinth.com/data/x/versions/u/sdlink-universal-3.1.0.jar', 'filename' => 'sdlink-universal-3.1.0.jar', 'primary' => true],
                        ['url' => 'https://cdn.modrinth.com/data/x/versions/u/sdlink-universal-3.1.0-sources.jar', 'filename' => 'sdlink-universal-3.1.0-sources.jar'],
                    ],
                ],
                [
                    'id' => 'evilHost000',
                    'name' => 'Universal elsewhere',
                    'version_type' => 'release',
                    'files' => [['url' => 'https://evil.example.com/sdlink-universal.jar', 'filename' => 'sdlink-universal.jar', 'primary' => true]],
                ],
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        CordServer::query()->delete();
        Cache::flush();

        parent::tearDown();
    }

    /** @return array{User, Server} */
    private function fabricServer(array $attributes = []): array
    {
        return $this->minecraftServer(['eula', 'mod/fabric'], '1.21.1', $attributes);
    }

    private function enable(User $user, Server $server, array $extra = [])
    {
        return $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/cord", array_merge(['enabled' => true], $extra));
    }

    public function testHiddenWhenExtensionOff(): void
    {
        $this->setExtension(Feature::CORD, false);
        [$user, $server] = $this->fabricServer();

        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/cord")->assertNotFound();
    }

    public function testSubusersCannotManageCord(): void
    {
        [, $server] = $this->fabricServer();
        $subuser = User::factory()->create();
        \Pterodactyl\Models\Subuser::query()->create(['user_id' => $subuser->id, 'server_id' => $server->id, 'permissions' => ['control.console']]);

        $this->actingAs($subuser)->getJson("/api/client/servers/{$server->uuid}/dacatz/cord")->assertNotFound();
    }

    public function testEnableInstallsUniversalBuildRendersConfigAndRestarts(): void
    {
        [$user, $server] = $this->fabricServer();
        $this->states->running($server);

        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/cord")
            ->assertOk()->assertJsonPath('configured', true)->assertJsonPath('unsupported', null);

        $this->enable($user, $server, ['channel_id' => '222222222222222222'])->assertOk();

        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame(CordServer::STATUS_ACTIVE, $cord->status, (string) $cord->error);
        $this->assertSame('sdlink-universal-3.1.0.jar', $cord->jar);
        $this->assertSame(['fabric', '1.21.1'], [$cord->loader, $cord->minecraft]);
        $this->assertSame([['url' => 'https://cdn.modrinth.com/data/x/versions/u/sdlink-universal-3.1.0.jar', 'path' => 'mods/sdlink-universal-3.1.0.jar']], $this->files->pulls);
        $this->assertSame(['restart'], $this->files->signals);

        $config = $this->files->files['config/simple-discord-link.toml'];
        $this->assertStringContainsString('botToken = "' . self::TOKEN . '"', $config);
        $this->assertStringContainsString('chatChannelID = "222222222222222222"', $config);
        $this->assertStringContainsString('serverName = "Da Catz"', $config);
        $this->assertStringContainsString('statusUpdateInterval = 0', $config);
        $this->assertStringContainsString('doTopicUpdates = false', $config);
        $this->assertStringContainsString('serverStarted = "**Server is online**"', $config);
        $this->assertStringNotContainsString('{{', $config);

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'loaders=["fabric"]')
            && str_contains(urldecode($request->url()), 'game_versions=["1.21.1"]'));
    }

    public function testRequiredLibraryModsAreAddedWhenMissing(): void
    {
        $this->app->make(CordSettings::class)->save(['project' => 'sdlinkdeps']);
        $jar = fn (string $name) => [['url' => "https://cdn.modrinth.com/data/x/versions/d/{$name}", 'filename' => $name, 'primary' => true]];
        Http::fake([
            'api.modrinth.com/v2/project/sdlinkdeps/version*' => Http::response([[
                'id' => 'sdlinkDeps1', 'name' => 'SDLink 3.4.5 Universal', 'version_type' => 'release',
                'files' => $jar('SimpleDiscordLink-Universal-3.4.5.jar'),
                'dependencies' => [
                    ['project_id' => 'P7dR8mSH', 'dependency_type' => 'required'],
                    ['project_id' => 'Nn8xWRA5', 'dependency_type' => 'required'],
                    ['project_id' => 'optional1', 'dependency_type' => 'optional'],
                ],
            ]]),
            'api.modrinth.com/v2/projects*' => function ($request) {
                $all = [
                    'P7dR8mSH' => ['id' => 'P7dR8mSH', 'slug' => 'fabric-api', 'title' => 'Fabric API'],
                    'Nn8xWRA5' => ['id' => 'Nn8xWRA5', 'slug' => 'craterlib', 'title' => 'CraterLib'],
                ];
                $ids = json_decode((string) ($request->data()['ids'] ?? urldecode(explode('ids=', $request->url())[1] ?? '[]')), true) ?: [];

                return Http::response(array_values(array_intersect_key($all, array_flip($ids))));
            },
            'api.modrinth.com/v2/project/craterlib/version*' => Http::response([[
                'id' => 'crater31', 'version_type' => 'release', 'files' => $jar('CraterLib-Fabric-1.21.1-3.1.0.jar'),
                'dependencies' => [['project_id' => 'P7dR8mSH', 'dependency_type' => 'required']],
            ]]),
            'api.modrinth.com/v2/project/fabric-api/version*' => Http::response([[
                'id' => 'fapi1', 'version_type' => 'release', 'files' => $jar('fabric-api-0.116.0+1.21.1.jar'),
            ]]),
        ]);

        // Fabric API is already there; only CraterLib is added, before SDLink.
        [$user, $server] = $this->fabricServer();
        $this->files->files['mods/fabric-api-0.115.0+1.21.1.jar'] = 'x';
        $this->enable($user, $server)->assertOk();

        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame(CordServer::STATUS_ACTIVE, $cord->status, (string) $cord->error);
        $this->assertSame(['mods/CraterLib-Fabric-1.21.1-3.1.0.jar', 'mods/SimpleDiscordLink-Universal-3.4.5.jar'], array_column($this->files->pulls, 'path'));

        // Neither is there: both are added once.
        [$user, $server] = $this->fabricServer();
        $this->files->files = [];
        $this->files->pulls = [];
        $this->enable($user, $server)->assertOk();
        $this->assertSame(
            ['mods/fabric-api-0.116.0+1.21.1.jar', 'mods/CraterLib-Fabric-1.21.1-3.1.0.jar', 'mods/SimpleDiscordLink-Universal-3.4.5.jar'],
            array_column($this->files->pulls, 'path'),
        );

        // Turning Cord off leaves the libraries in place.
        $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/cord", ['enabled' => false])->assertOk();
        $this->assertArrayHasKey('mods/CraterLib-Fabric-1.21.1-3.1.0.jar', $this->files->files);
        $this->assertArrayNotHasKey('mods/SimpleDiscordLink-Universal-3.4.5.jar', $this->files->files);
    }

    public function testMissingLibraryBuildIsReported(): void
    {
        $this->app->make(CordSettings::class)->save(['project' => 'sdlinknolib']);
        Http::fake([
            'api.modrinth.com/v2/project/sdlinknolib/version*' => Http::response([[
                'id' => 'sdlinkNoLib', 'version_type' => 'release',
                'files' => [['url' => 'https://cdn.modrinth.com/data/x/versions/d/sdlink-universal-9.jar', 'filename' => 'sdlink-universal-9.jar', 'primary' => true]],
                'dependencies' => [['project_id' => 'Nn8xWRA5', 'dependency_type' => 'required']],
            ]]),
            'api.modrinth.com/v2/projects*' => Http::response([['id' => 'Nn8xWRA5', 'slug' => 'craterlib', 'title' => 'CraterLib']]),
            'api.modrinth.com/v2/project/craterlib/version*' => Http::response([]),
        ]);
        [$user, $server] = $this->fabricServer();

        $this->enable($user, $server)->assertOk();

        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame(CordServer::STATUS_FAILED, $cord->status);
        $this->assertSame('Simple Discord Link needs CraterLib, which has no build for Fabric 1.21.1 yet.', $cord->error);
        $this->assertSame([], $this->files->pulls);
    }

    public function testOfflineServerIsNotStarted(): void
    {
        [$user, $server] = $this->fabricServer();

        $this->enable($user, $server)->assertOk();

        $this->assertSame([], $this->files->signals);
        $this->assertArrayHasKey('mods/sdlink-universal-3.1.0.jar', $this->files->files);
    }

    public function testPrimaryServerAndNameInStartStopMessages(): void
    {
        [$user, $server] = $this->fabricServer(['name' => 'Survival "SMP"']);
        $this->app->make(CordSettings::class)->save(['primary_server_id' => $server->id, 'name_in_start_stop' => true, 'server_name' => 'Cat House']);

        $this->enable($user, $server)->assertOk();

        $config = $this->files->files['config/simple-discord-link.toml'];
        $this->assertStringContainsString('statusUpdateInterval = 30', $config);
        $this->assertStringContainsString('doTopicUpdates = true', $config);
        $this->assertStringContainsString('chatChannelID = "111111111111111111"', $config);
        $this->assertStringContainsString('serverName = "Cat House"', $config);
        $this->assertStringContainsString('serverStarted = "**Survival \"SMP\" is online**"', $config);
        $this->assertStringContainsString('serverStopped = "**Survival \"SMP\" is offline**"', $config);
    }

    public function testDisableRemovesJarAndConfig(): void
    {
        [$user, $server] = $this->fabricServer();
        $this->files->files['mods/other-mod.jar'] = 'x';
        $this->enable($user, $server)->assertOk();
        $this->states->running($server);

        $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/cord", ['enabled' => false])->assertOk();

        $this->assertSame(['mods/other-mod.jar'], array_keys($this->files->files));
        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame([CordServer::STATUS_OFF, false, null], [$cord->status, $cord->enabled, $cord->jar]);
        $this->assertSame(['restart'], $this->files->signals);
    }

    public function testChangingOverridesRewritesConfigOnly(): void
    {
        [$user, $server] = $this->fabricServer();
        $this->enable($user, $server)->assertOk();
        $this->files->pulls = [];

        $this->enable($user, $server, ['server_name' => 'Nether Club'])->assertOk();

        $this->assertSame([], $this->files->pulls);
        $this->assertStringContainsString('serverName = "Nether Club"', $this->files->files['config/simple-discord-link.toml']);
    }

    public function testRefusesUnsupportedServersAndMissingSetup(): void
    {
        // The default test egg (BungeeCord) has no mod loader.
        [$user, $server] = $this->generateTestAccount();
        $this->enable($user, $server)->assertStatus(422)->assertJsonPath('errors.0.detail', 'Cord needs a Fabric, Quilt, Forge or NeoForge server.');

        [$user, $server] = $this->fabricServer();
        $this->enable($user, $server, ['channel_id' => '12'])->assertStatus(422);

        $this->app->make(CordSettings::class)->save(['clear_token' => true]);
        $this->enable($user, $server)->assertStatus(422);
        $this->assertSame(0, CordServer::query()->where('enabled', true)->count());
    }

    public function testExistingSdlinkJarIsNotDuplicated(): void
    {
        [$user, $server] = $this->fabricServer();
        $this->files->files['mods/sdlink-forge-2.0.jar'] = 'x';

        $this->enable($user, $server)->assertOk();

        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame(CordServer::STATUS_FAILED, $cord->status);
        $this->assertStringContainsString('sdlink-forge-2.0.jar', (string) $cord->error);
        $this->assertSame([], $this->files->pulls);
    }

    public function testAdminSettingsKeepTokenEncryptedAndResyncServers(): void
    {
        [$user, $server] = $this->fabricServer();
        $this->enable($user, $server)->assertOk();
        $admin = User::factory()->create(['root_admin' => true]);

        $stored = Setting::query()->where('key', CordSettings::PREFIX . 'bot_token')->value('value');
        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);

        // The API requests above switched the default guard; the admin area uses the session guard.
        $this->actingAs($admin, 'web')->get('/admin/dacatz/cord')->assertOk()
            ->assertSee($server->name)->assertDontSee(self::TOKEN);

        Bus::fake([CordJob::class]);
        $this->actingAs($admin, 'web')->patch('/admin/dacatz/cord', [
            'channel_id' => '333333333333333333',
            'server_name' => 'Da Catz',
            'primary_server_id' => $server->id,
            'name_in_start_stop' => '1',
        ])->assertRedirect('/admin/dacatz/cord');

        $settings = $this->app->make(CordSettings::class);
        $this->assertSame(self::TOKEN, $settings->token(), 'An empty token field keeps the saved token.');
        $this->assertSame($server->id, $settings->primaryServerId());
        $this->assertTrue($settings->nameInStartStop());
        Bus::assertDispatched(CordJob::class, fn (CordJob $job) => $job->serverId === $server->id && $job->action === CordJob::CONFIG);
    }
}
