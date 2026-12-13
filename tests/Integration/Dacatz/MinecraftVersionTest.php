<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Pterodactyl\Dacatz\Hooks;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\EggVariable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Dacatz\Cord\CordSettings;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Minecraft\ServerTarget;
use Pterodactyl\Dacatz\Minecraft\VersionDetector;
use Pterodactyl\Dacatz\Minecraft\MinecraftVersions;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

/**
 * HANDOFF-3: the Minecraft version a server really runs (not today's
 * "latest"), pinning "latest" on install, and the version picker.
 */
class MinecraftVersionTest extends DacatzTestCase
{
    private FakeServerFiles $files;

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::MINECRAFT_VERSIONS, true);
        $this->files = new FakeServerFiles();
        $this->app->instance(ServerFiles::class, $this->files);
        Cache::flush();

        Http::fake([
            // Fabric meta: newest first, snapshots marked unstable.
            'meta.fabricmc.net/v2/versions/game' => Http::response([
                ['version' => '26.5-snapshot-2', 'stable' => false],
                ['version' => '26.4', 'stable' => true],
                ['version' => '1.21.11', 'stable' => true],
                ['version' => '1.21.10', 'stable' => true],
                ['version' => '25w14a', 'stable' => false],
            ]),
            'fill.papermc.io/v3/projects/paper' => Http::response([
                'versions' => ['1.21' => ['1.21.11', '1.21.10', '1.21.11-rc3'], '26' => ['26.4']],
            ]),
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '26.4', 'version_type' => 'release'],
                ['version' => '1.21.11', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/project/sdlink/version*' => Http::response([]),
            '*' => Http::response([], 404),
        ]);
    }

    protected function tearDown(): void
    {
        Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        CordServer::query()->delete();
        Cache::flush();

        parent::tearDown();
    }

    /** Owners can edit the version variable, as in the stock Minecraft eggs. */
    protected function minecraftServer(array $features = ['eula', 'mod/fabric'], string $version = '1.21.1', array $attributes = []): array
    {
        [$user, $server] = parent::minecraftServer($features, $version, $attributes);
        EggVariable::query()->where('egg_id', $server->egg_id)->where('env_variable', 'MINECRAFT_VERSION')
            ->update(['user_viewable' => true, 'user_editable' => true]);

        return [$user, $server->refresh()];
    }

    private function detector(): VersionDetector
    {
        return $this->app->make(VersionDetector::class);
    }

    private function minecraft(Server $server): ?string
    {
        return $this->app->make(ServerTarget::class)->minecraft($server->refresh());
    }

    private function variable(Server $server): string
    {
        return (string) $this->detector()->variable($server->refresh())['value'];
    }

    public function testTheServerLogBeatsLatest(): void
    {
        [, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $this->files->files['logs/latest.log'] = "[12:00:00] [main/INFO]: Loading Minecraft 1.21.11 with Fabric Loader 0.20.1\n"
            . "[12:00:02] [Server thread/INFO]: Starting minecraft server version 1.21.11\n";

        $found = $this->detector()->detect($server, 'fabric');
        $this->assertSame('1.21.11', $found['version']);
        $this->assertSame(VersionDetector::SOURCE_LOG, $found['source']);
        $this->assertFalse($found['guessed']);
        $this->assertSame('1.21.11', $this->minecraft($server), 'Not the 26.4 that "latest" means today.');
    }

    public function testLoaderFilesWhenThereIsNoLog(): void
    {
        [, $paper] = $this->minecraftServer(['eula', 'plugin/paper'], 'latest');
        $this->files->files['version_history.json'] = json_encode(['currentVersion' => '1.21.11-133-a1b2c3d (MC: 1.21.11)']);
        $this->assertSame(['1.21.11', 'version_history.json'], $this->detector()->fromFiles($paper, 'paper'));

        $this->files->files = ['cache/mojang_1.21.10.jar' => 'x'];
        $this->assertSame('1.21.10', $this->detector()->fromFiles($paper, 'paper')[0]);

        $this->files->files = ['libraries/net/minecraft/server/1.20.1-20230612.114412/server-1.20.1.jar' => 'x'];
        $this->assertSame('1.20.1', $this->detector()->fromFiles($paper, 'neoforge')[0]);

        $this->files->files = [
            '.fabric/server/1.21.11-server.jar' => 'x',
            '.fabric/server/fabric-loader-server-0.20.1-minecraft-1.21.11.jar' => 'x',
        ];
        $this->assertSame('1.21.11', $this->detector()->fromFiles($paper, 'fabric')[0]);

        // The vanilla bundler's folder; with leftovers from an upgrade the newest wins.
        $this->files->files = ['versions/1.21.10/server-1.21.10.jar' => 'x', 'versions/1.21.11/server-1.21.11.jar' => 'x'];
        $this->assertSame('1.21.11', $this->detector()->fromFiles($paper, null)[0]);
    }

    public function testVersionJsonInsideTheServerJar(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('zip extension missing');
        }
        [, $server] = $this->minecraftServer(['eula'], 'latest');
        $path = tempnam(sys_get_temp_dir(), 'jar');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('version.json', json_encode(['id' => '1.21.11', 'name' => '1.21.11']));
        $zip->close();
        $this->files->files['server.jar'] = file_get_contents($path);
        unlink($path);

        $this->assertSame(['1.21.11', 'server.jar!/version.json'], $this->detector()->fromFiles($server, null));
    }

    public function testARealVariableIsUsedAndLatestIsAGuess(): void
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], '1.21.10');
        $this->assertSame(['version' => '1.21.10', 'source' => 'variable', 'guessed' => false, 'detail' => 'MINECRAFT_VERSION'], $this->detector()->detect($server, 'fabric'));

        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $found = $this->detector()->detect($server, 'fabric');
        $this->assertSame('26.4', $found['version'], 'Newest stable from Fabric meta, not the snapshot.');
        $this->assertTrue($found['guessed']);

        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/minecraft")
            ->assertOk()
            ->assertJsonPath('version', '26.4')
            ->assertJsonPath('guessed', true)
            ->assertJsonPath('loader', 'fabric')
            ->assertJsonPath('variable.value', 'latest')
            ->assertJsonPath('picker', true);
    }

    public function testDetectionIsCachedUntilForgotten(): void
    {
        [, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $this->files->files['logs/latest.log'] = "Starting minecraft server version 1.21.10\n";
        $this->assertSame('1.21.10', $this->minecraft($server));

        $this->files->files['logs/latest.log'] = "Starting minecraft server version 1.21.11\n";
        $this->assertSame('1.21.10', $this->minecraft($server), 'Cached.');

        // A reinstall (or modpack install, or version change) forgets it.
        Hooks::modpackInstalled($server);
        $this->assertSame('1.21.11', $this->minecraft($server));

        // Changing the variable changes the cache key too.
        $this->files->files = [];
        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $this->detector()->variable($server)['id']],
            ['variable_value' => '1.21.9'],
        );
        $this->assertSame('1.21.9', $this->minecraft($server));
    }

    public function testInstallPinsLatestToTheRealVersion(): void
    {
        // "latest" for Paper right now is what the install script downloaded. A log
        // left over from before the reinstall must not pin the old version.
        [, $server] = $this->minecraftServer(['eula', 'plugin/paper'], 'latest');
        $this->files->files['logs/latest.log'] = "Starting minecraft server version 1.21.11\n";
        $this->files->modified['logs/latest.log'] = time() - 3 * 86400;
        $server->forceFill(['installed_at' => now()])->save();

        Hooks::installFinished($server, true);
        $this->assertSame('26.4', $this->variable($server));
        $this->assertSame('26.4', $this->minecraft($server), 'Detection reads the pinned variable until the next boot writes a log.');

        // A real version, a failed install, or the extension off: left alone.
        [, $pinned] = $this->minecraftServer(['eula', 'plugin/paper'], '1.21.10');
        Hooks::installFinished($pinned, true);
        $this->assertSame('1.21.10', $this->variable($pinned));

        [, $failed] = $this->minecraftServer(['eula', 'plugin/paper'], 'latest');
        Hooks::installFinished($failed, false);
        $this->assertSame('latest', $this->variable($failed));

        $this->setExtension(Feature::MINECRAFT_VERSIONS, false);
        [, $off] = $this->minecraftServer(['eula', 'plugin/paper'], 'latest');
        Hooks::installFinished($off, true);
        $this->assertSame('latest', $this->variable($off));
    }

    public function testCordAndOptimizeUseTheDetectedVersion(): void
    {
        $this->setExtension(Feature::CORD, true);
        $this->app->make(CordSettings::class)->save(['bot_token' => 'test-token', 'channel_id' => '111111111111111111']);
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $this->files->files['logs/latest.log'] = "Starting minecraft server version 1.21.11\n";

        $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/cord", ['enabled' => true])->assertOk();

        $cord = CordServer::query()->where('server_id', $server->id)->firstOrFail();
        $this->assertSame(CordServer::STATUS_FAILED, $cord->status);
        $this->assertSame('No Simple Discord Link build for Fabric 1.21.11 yet.', $cord->error);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sdlink/version') && str_contains(urldecode($request->url()), '["1.21.11"]'));
    }

    public function testVersionListsAreFilteredAndCached(): void
    {
        $versions = $this->app->make(MinecraftVersions::class);
        $this->assertSame(['26.4', '1.21.11', '1.21.10'], array_column($versions->list('fabric'), 'id'));
        $this->assertSame(['26.5-snapshot-2', '26.4', '1.21.11', '1.21.10', '25w14a'], array_column($versions->list('fabric', true), 'id'));
        $this->assertSame(['26.4', '1.21.11', '1.21.11-rc3', '1.21.10'], array_column($versions->list('paper', true), 'id'), 'Paper groups sorted newest first; rc before its release.');
        $this->assertSame('26.4', $versions->latest('paper'));

        Http::fake(['*' => Http::response([], 500)]);
        $this->assertSame('26.4', $versions->latest('fabric'), 'Served from the cache.');

        $this->assertSame('1.21.1', MinecraftVersions::neoforgeMinecraft('21.1.77'));
        $this->assertSame('1.21', MinecraftVersions::neoforgeMinecraft('21.0.10-beta'));
        $this->assertSame('26.1', MinecraftVersions::neoforgeMinecraft('26.1.0.5'));
        $this->assertSame('1.20.1', MinecraftVersions::forgeMinecraft('1.20.1-47.2.0'));
    }

    public function testPickerChangesTheVersionAndReinstalls(): void
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $this->files->files['logs/latest.log'] = "Starting minecraft server version 1.21.11\n";
        $url = "/api/client/servers/{$server->uuid}/dacatz/minecraft";

        $this->actingAs($user)->getJson("$url/versions")->assertOk()
            ->assertJsonPath('latest', '26.4')
            ->assertJsonPath('versions.0.id', '26.4')
            ->assertJsonCount(3, 'versions');
        $this->actingAs($user)->getJson("$url/versions?snapshots=1")->assertOk()->assertJsonCount(5, 'versions');

        $this->actingAs($user)->putJson($url, ['version' => '9.9.9'])->assertStatus(422);

        // A downgrade needs an explicit confirmation.
        $this->actingAs($user)->putJson($url, ['version' => '1.21.10'])->assertStatus(409)
            ->assertJsonPath('errors.0.detail', 'Going from 1.21.11 down to 1.21.10 can break the world. Confirm the downgrade to continue.');
        $this->assertSame('latest', $this->variable($server));

        $daemon = \Mockery::mock(DaemonServerRepository::class);
        $this->app->instance(DaemonServerRepository::class, $daemon);
        $daemon->expects('setServer')->andReturnSelf()->getMock()->expects('reinstall')->andReturnUndefined();

        $this->actingAs($user)->putJson($url, ['version' => '1.21.10', 'confirm_downgrade' => true, 'reinstall' => true])
            ->assertOk()
            ->assertJsonPath('variable.value', '1.21.10');
        $this->assertSame('1.21.10', $this->variable($server));
        $this->assertSame(Server::STATUS_INSTALLING, $server->refresh()->status);

        // Upgrades and "latest" need no confirmation; no reinstall unless asked.
        $this->actingAs($user)->putJson($url, ['version' => '26.4'])->assertOk();
        $this->actingAs($user)->putJson($url, ['version' => 'latest'])->assertOk()->assertJsonPath('variable.value', 'latest');
    }

    public function testPickerRespectsTheFlagPermissionsAndLockedVariables(): void
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], '1.21.11');
        $url = "/api/client/servers/{$server->uuid}/dacatz/minecraft";

        // A subuser without startup.update can see the version but not change it.
        $subuser = User::factory()->create();
        \Pterodactyl\Models\Subuser::query()->create([
            'user_id' => $subuser->id,
            'server_id' => $server->id,
            'permissions' => [\Pterodactyl\Models\Permission::ACTION_WEBSOCKET_CONNECT],
        ]);
        $this->actingAs($subuser)->getJson($url)->assertOk()->assertJsonPath('version', '1.21.11');
        $this->actingAs($subuser)->putJson($url, ['version' => '26.4'])->assertForbidden();

        EggVariable::query()->where('egg_id', $server->egg_id)->where('env_variable', 'MINECRAFT_VERSION')->update(['user_editable' => false]);
        $this->actingAs($user)->putJson($url, ['version' => '26.4'])->assertStatus(422);

        $this->setExtension(Feature::MINECRAFT_VERSIONS, false);
        $this->actingAs($user)->putJson($url, ['version' => '26.4'])->assertNotFound();
        $this->actingAs($user)->getJson("$url/versions")->assertNotFound();
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('picker', false);
    }

    public function testSelfServiceCreateTakesTheVersion(): void
    {
        $this->setExtension(Feature::PLANS, true);
        // The daemon side of server creation (bound before the first request resolves the controller).
        $daemon = \Mockery::mock(DaemonServerRepository::class);
        $this->app->instance(DaemonServerRepository::class, $daemon);
        $daemon->shouldReceive('setServer')->andReturnSelf();
        $daemon->shouldReceive('create')->andReturnUndefined();
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], 'latest');
        $this->givePlan($user);
        $server->node->forceFill(['memory' => 65536, 'disk' => 1048576, 'public' => true, 'maintenance_mode' => false])->save();
        \Pterodactyl\Models\Allocation::factory()->create(['node_id' => $server->node_id]);
        $egg = $server->egg;

        $this->actingAs($user)->getJson('/api/client/account/plan')->assertOk()
            ->assertJsonFragment(['id' => $egg->id, 'minecraft' => ['loader' => 'fabric', 'variable' => 'MINECRAFT_VERSION']]);
        $this->actingAs($user)->getJson("/api/client/account/plan/minecraft-versions?egg_id={$egg->id}")->assertOk()
            ->assertJsonPath('loader', 'fabric')
            ->assertJsonPath('latest', '26.4');

        $body = ['name' => 'picked', 'egg_id' => $egg->id, 'memory' => 2048, 'cpu' => 100, 'disk' => 4096];
        $this->actingAs($user)->postJson('/api/client/account/plan/servers', $body + ['minecraft_version' => '9.9.9'])
            ->assertStatus(422);

        $response = $this->actingAs($user)->postJson('/api/client/account/plan/servers', $body + ['minecraft_version' => '1.21.11']);
        $response->assertCreated();
        $created = Server::query()->where('uuid', $response->json('uuid'))->firstOrFail();
        $this->assertSame('1.21.11', $this->variable($created));
    }
}
