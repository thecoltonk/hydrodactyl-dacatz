<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\ServerOperation;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Optimize\JvmFlags;
use Pterodactyl\Dacatz\Optimize\ConfigTuner;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;

class OptimizeTest extends DacatzTestCase
{
    private const STARTUP = 'java -Xms128M -XX:MaxRAMPercentage=95.0 -Dterminal.jline=false -jar {{SERVER_JARFILE}}';

    private FakeServerFiles $files;

    private FakeServerStates $states;

    /** slug => project */
    private array $projects = [];

    /** slug => versions */
    private array $versions = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::AUTO_OPTIMIZE, true);
        $this->states = $this->fakeStates();
        $this->files = new FakeServerFiles();
        $this->app->instance(ServerFiles::class, $this->files);
        $this->app->forgetInstance(AutoOptimizer::class);

        $project = fn (string $id, string $slug, string $title, string $side = 'required') => ['id' => $id, 'slug' => $slug, 'title' => $title, 'server_side' => $side];
        foreach ([
            $project('gvQqBUqZ', 'lithium', 'Lithium'),
            $project('uXXizFIs', 'ferrite-core', 'FerriteCore'),
            $project('nmDcB62a', 'modernfix', 'ModernFix'),
            $project('fQEb0iXm', 'krypton', 'Krypton'),
            $project('VSNURh3q', 'c2me-fabric', 'Concurrent Chunk Management Engine'),
            $project('Ps1zyz6x', 'scalablelux', 'ScalableLux', 'unsupported'),
            $project('fALzjamp', 'chunky', 'Chunky'),
            $project('P7dR8mSH', 'fabric-api', 'Fabric API'),
        ] as $row) {
            $this->projects[$row['slug']] = $row;
        }
        $version = fn (string $id, string $file, string $type = 'release', array $deps = []) => [
            'id' => $id, 'version_type' => $type, 'dependencies' => $deps,
            'files' => [['url' => "https://cdn.modrinth.com/data/x/versions/$id/$file", 'filename' => $file, 'primary' => true]],
        ];
        $this->versions = [
            'lithium' => [$version('lith0001', 'lithium-fabric-0.15.0.jar')],
            'ferrite-core' => [$version('ferr0002', 'ferritecore-7.1.0-fabric.jar', 'beta'), $version('ferr0001', 'ferritecore-7.0.2-fabric.jar')],
            'modernfix' => [],
            'krypton' => [$version('kryp0001', 'krypton-0.2.8.jar', 'release', [['project_id' => 'gvQqBUqZ', 'dependency_type' => 'incompatible']])],
            'c2me-fabric' => [$version('c2me0001', 'c2me-fabric-0.3.0.jar', 'beta', [['project_id' => 'P7dR8mSH', 'dependency_type' => 'required']])],
            'scalablelux' => [$version('scal0001', 'ScalableLux-0.1.jar')],
            'chunky' => [$version('chun0001', 'Chunky-Fabric-1.4.16.jar')],
        ];

        Http::fake(function ($request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if ($path === '/v2/projects') {
                $ids = (array) json_decode((string) ($query['ids'] ?? '[]'), true);

                return Http::response(array_values(array_filter($this->projects, fn ($p) => in_array($p['slug'], $ids, true) || in_array($p['id'], $ids, true))));
            }
            if (preg_match('#^/v2/project/([^/]+)/version$#', $path, $m)) {
                $loaders = (array) json_decode((string) ($query['loaders'] ?? '[]'), true);
                // Chunky also has a Paper plugin build.
                if ($m[1] === 'chunky' && in_array('paper', $loaders, true)) {
                    return Http::response([[
                        'id' => 'chunP001', 'version_type' => 'release', 'dependencies' => [],
                        'files' => [['url' => 'https://cdn.modrinth.com/data/x/versions/chunP001/Chunky-Bukkit-1.4.16.jar', 'filename' => 'Chunky-Bukkit-1.4.16.jar', 'primary' => true]],
                    ]]);
                }

                return Http::response($this->versions[$m[1]] ?? [], isset($this->versions[$m[1]]) ? 200 : 404);
            }

            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        OptimizeServer::query()->delete();
        CordServer::query()->delete();
        Cache::flush();

        parent::tearDown();
    }

    /** @return array{User, Server} */
    private function fabricServer(): array
    {
        [$user, $server] = $this->minecraftServer(['eula', 'mod/fabric'], '1.21.1', ['memory' => 4096, 'cpu' => 200, 'startup' => self::STARTUP]);
        $this->files->files['mods/lithium-fabric-mc1.21.1-0.14.0.jar'] = 'from the pack';

        return [$user, $server];
    }

    private function setState(Server $server, string $state, int $uptimeMs = 0): void
    {
        $this->states->states[$server->id] = $state;
        $this->states->nodes[$server->node_id][$server->uuid] = ['state' => $state, 'uptime' => $uptimeMs, 'memory_bytes' => 0, 'memory_limit_bytes' => 0, 'cpu_absolute' => 0.0, 'disk_bytes' => 0];
    }

    private function tick(): void
    {
        $this->artisan('dacatz:auto-optimize')->assertSuccessful();
    }

    private function row(Server $server): OptimizeServer
    {
        return OptimizeServer::query()->where('server_id', $server->id)->firstOrFail();
    }

    private function optimizedFabricServer(): array
    {
        [$user, $server] = $this->fabricServer();
        OptimizeServer::query()->updateOrCreate(['server_id' => $server->id], ['status' => OptimizeServer::STATUS_PENDING]);
        $this->tick();

        return [$user, $server->refresh()];
    }

    public function testNewServersAreQueuedOnlyWhenTheAdditionIsOn(): void
    {
        [, $server] = $this->generateTestAccount();
        $this->assertSame(OptimizeServer::STATUS_PENDING, $this->row($server)->status);
        $this->assertSame('created', $this->row($server)->trigger);

        $this->setExtension(Feature::AUTO_OPTIMIZE, false);
        [, $other] = $this->generateTestAccount();
        $this->assertFalse(OptimizeServer::query()->where('server_id', $other->id)->exists());
    }

    public function testWaitsForOtherOperationsToFinish(): void
    {
        [, $server] = $this->fabricServer();
        OptimizeServer::query()->updateOrCreate(['server_id' => $server->id], ['status' => OptimizeServer::STATUS_PENDING]);
        $operation = ServerOperation::query()->create([
            'operation_id' => \Ramsey\Uuid\Uuid::uuid4()->toString(), 'server_id' => $server->id, 'user_id' => $server->owner_id,
            'type' => 'modpack', 'status' => ServerOperation::STATUS_RUNNING, 'message' => 'Installing',
        ]);

        $this->tick();
        $this->assertSame(OptimizeServer::STATUS_PENDING, $this->row($server)->status);

        $operation->update(['status' => ServerOperation::STATUS_COMPLETED]);
        $this->tick();
        $this->assertSame(OptimizeServer::STATUS_AWAITING_BOOT, $this->row($server)->status);
    }

    public function testPicksModsTunesJvmAndSimulationDistance(): void
    {
        [, $server] = $this->optimizedFabricServer();
        $row = $this->row($server);

        $this->assertSame(OptimizeServer::STATUS_AWAITING_BOOT, $row->status, (string) $row->notice);
        $this->assertSame(['fabric', '1.21.1'], [$row->loader, $row->minecraft]);
        $this->assertSame(['FerriteCore', 'Chunky'], array_column($row->added, 'title'));
        // Release preferred over a newer beta.
        $this->assertArrayHasKey('mods/ferritecore-7.0.2-fabric.jar', $this->files->files);
        $this->assertArrayHasKey('mods/Chunky-Fabric-1.4.16.jar', $this->files->files);

        $skipped = array_column($row->skipped, 'reason', 'slug');
        $this->assertSame('already in the pack', $skipped['lithium']);
        $this->assertSame('no build for Fabric 1.21.1', $skipped['modernfix']);
        $this->assertSame('incompatible with Lithium', $skipped['krypton']);
        $this->assertSame('needs Fabric API, which isn\'t installed', $skipped['c2me-fabric']);
        $this->assertSame('client-side only', $skipped['scalablelux']);

        // 4 GB container: heap 4096 - 614 MB, egg flags replaced, the rest kept.
        $this->assertSame(JvmFlags::apply(self::STARTUP, 4096), $server->startup);
        $this->assertStringStartsWith('java -Xms3482M -Xmx3482M -XX:+UseG1GC', $server->startup);
        $this->assertStringNotContainsString('MaxRAMPercentage', $server->startup);
        $this->assertStringEndsWith('-Dterminal.jline=false -jar {{SERVER_JARFILE}}', $server->startup);
        $this->assertSame(self::STARTUP, $row->original_startup);
        $this->assertSame(1, $this->files->syncs);

        $this->assertSame("simulation-distance=6\n", $this->files->files['server.properties']);
        $this->assertSame(['radius' => 1000, 'state' => 'queued'], $row->changes['pregen']);
        $this->assertSame([], $this->files->signals, 'An offline server is not started.');
    }

    public function testSuccessfulFirstBootStartsPregen(): void
    {
        [, $server] = $this->optimizedFabricServer();

        $this->setState($server, 'starting');
        $this->tick();
        $this->assertNotNull($this->row($server)->boot_started_at);

        $this->setState($server, 'running', 120_000);
        $this->tick();

        $row = $this->row($server);
        $this->assertSame(OptimizeServer::STATUS_DONE, $row->status);
        $this->assertSame(['chunky radius 1000', 'chunky start'], $this->files->commands);
        $this->assertSame('started', $row->changes['pregen']['state']);
    }

    public function testCrashedFirstBootRollsBackAndShowsNotice(): void
    {
        [$user, $server] = $this->optimizedFabricServer();
        $this->files->files['logs/latest.log'] = "[main/INFO]: Loading Minecraft 1.21.1\n[main/ERROR]: Mixin apply failed\n";

        $this->setState($server, 'starting');
        $this->tick();
        $this->setState($server, 'offline');
        $this->tick();

        $row = $this->row($server);
        $this->assertSame(OptimizeServer::STATUS_ROLLED_BACK, $row->status);
        $this->assertArrayNotHasKey('mods/ferritecore-7.0.2-fabric.jar', $this->files->files);
        $this->assertArrayNotHasKey('mods/Chunky-Fabric-1.4.16.jar', $this->files->files);
        $this->assertArrayHasKey('mods/lithium-fabric-mc1.21.1-0.14.0.jar', $this->files->files, 'The pack\'s own mods stay.');
        $this->assertSame(self::STARTUP, $server->refresh()->startup);
        $this->assertStringContainsString('removed the 2 mod(s) it added (FerriteCore, Chunky)', (string) $row->notice);
        $this->assertStringContainsString('original startup flags back', (string) $row->notice);

        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/optimize")
            ->assertOk()->assertJsonPath('status', 'rolled_back')->assertJsonPath('notice_dismissed', false);
        $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/dacatz/optimize/dismiss")
            ->assertOk()->assertJsonPath('notice_dismissed', true);

        // It doesn't retry by itself.
        $this->tick();
        $this->assertSame(OptimizeServer::STATUS_ROLLED_BACK, $this->row($server)->status);
    }

    /** Found by tests/e2e: a crash within seconds happened between two ticks and was never seen. */
    public function testCrashBetweenTwoTicksIsStillCaught(): void
    {
        [, $server] = $this->optimizedFabricServer();
        $this->files->files['logs/latest.log'] = "[main/ERROR]: Incompatible mods found!\n";

        // The panel sent the start; by the next tick the server is already offline again.
        $this->app->make(\Pterodactyl\Dacatz\Power\StartGuard::class)->afterSignal($server, 'start');
        $this->assertNotNull($this->row($server)->boot_started_at);
        $this->setState($server, 'offline');
        $this->tick();

        $this->assertSame(OptimizeServer::STATUS_ROLLED_BACK, $this->row($server)->status);
    }

    public function testCrashReportCountsEvenWhenTheServerLoggedAStop(): void
    {
        [, $server] = $this->optimizedFabricServer();
        $this->files->files['logs/latest.log'] = "Exception in server tick loop\nStopping server\n";
        $this->files->files['crash-reports/crash-2026-12-12_10.00.00-server.txt'] = 'boom';

        $this->setState($server, 'starting');
        $this->tick();
        $this->setState($server, 'offline');
        $this->tick();

        $this->assertSame(OptimizeServer::STATUS_ROLLED_BACK, $this->row($server)->status);
    }

    public function testEulaStopAndCleanStopsAreNotCrashes(): void
    {
        [, $server] = $this->optimizedFabricServer();

        $this->files->files['logs/latest.log'] = "You need to agree to the EULA in order to run the server. Go to eula.txt for more info.\n";
        $this->setState($server, 'starting');
        $this->tick();
        $this->setState($server, 'offline');
        $this->tick();
        $row = $this->row($server);
        $this->assertSame(OptimizeServer::STATUS_AWAITING_BOOT, $row->status);
        $this->assertNull($row->boot_started_at);

        $this->files->files['logs/latest.log'] = "Preparing level \"world\"\nStopping server\nSaving worlds\n";
        $this->setState($server, 'starting');
        $this->tick();
        $this->setState($server, 'offline');
        $this->tick();
        $this->assertSame(OptimizeServer::STATUS_AWAITING_BOOT, $this->row($server)->status);
        $this->assertArrayHasKey('mods/ferritecore-7.0.2-fabric.jar', $this->files->files);
    }

    public function testStuckStartingIsKilledAndRolledBack(): void
    {
        [, $server] = $this->optimizedFabricServer();
        $this->setState($server, 'starting');
        $this->tick();

        $this->travel(AutoOptimizer::BOOT_TIMEOUT_MINUTES + 1)->minutes();
        $this->tick();

        $this->assertSame(OptimizeServer::STATUS_ROLLED_BACK, $this->row($server)->status);
        $this->assertSame(['kill'], $this->files->signals);
    }

    public function testPaperServersGetConfigTuningAndChunkyPlugin(): void
    {
        [, $server] = $this->minecraftServer(['eula', 'plugin/paper'], '1.21.4', ['memory' => 8192, 'cpu' => 400, 'startup' => self::STARTUP]);
        $this->files->files['spigot.yml'] = "settings:\n  debug: false\nworld-settings:\n  default:\n    view-distance: default\n    entity-activation-range:\n      animals: 32\n";
        OptimizeServer::query()->updateOrCreate(['server_id' => $server->id], ['status' => OptimizeServer::STATUS_PENDING]);

        $this->tick();

        $row = $this->row($server);
        $this->assertSame(OptimizeServer::STATUS_AWAITING_BOOT, $row->status, (string) $row->notice);
        $this->assertSame(['Chunky'], array_column($row->added, 'title'));
        $this->assertArrayHasKey('plugins/Chunky-Bukkit-1.4.16.jar', $this->files->files);
        $this->assertSame(['spigot.yml'], $row->changes['paper']);
        $spigot = \Symfony\Component\Yaml\Yaml::parse($this->files->files['spigot.yml']);
        $this->assertSame(16, $spigot['world-settings']['default']['entity-activation-range']['animals']);
        $this->assertSame('default', $spigot['world-settings']['default']['view-distance'], 'Other settings are kept.');
        $this->assertFalse($spigot['settings']['debug']);
        $this->assertSame("simulation-distance=8\n", $this->files->files['server.properties']);

        // paper-world-defaults.yml only appears after the first start; tuned then.
        $this->files->files[ConfigTuner::PAPER_WORLD] = "_version: 30\nenvironment:\n  optimize-explosions: false\n";
        $this->setState($server, 'running', 300_000);
        $this->tick();
        $this->tick();
        $paper = \Symfony\Component\Yaml\Yaml::parse($this->files->files[ConfigTuner::PAPER_WORLD]);
        $this->assertTrue($paper['environment']['optimize-explosions']);
        $this->assertSame(30, $paper['_version']);
        $this->assertSame(28, $paper['entities']['spawning']['despawn-ranges']['monster']['soft']);
    }

    public function testModpackInstallRequeuesOptimizeAndCord(): void
    {
        [, $server] = $this->optimizedFabricServer();
        CordServer::query()->create(['server_id' => $server->id, 'enabled' => true, 'status' => CordServer::STATUS_ACTIVE, 'jar' => 'sdlink.jar']);
        \Illuminate\Support\Facades\Bus::fake([CordJob::class]);

        \Pterodactyl\Dacatz\Hooks::modpackInstalled($server);

        $row = $this->row($server);
        $this->assertSame([OptimizeServer::STATUS_PENDING, 'modpack', null], [$row->status, $row->trigger, $row->added]);
        \Illuminate\Support\Facades\Bus::assertDispatched(CordJob::class, fn ($job) => $job->serverId === $server->id && $job->action === CordJob::ENABLE);
    }

    public function testOwnerCanToggleRerunAndUndo(): void
    {
        [$user, $server] = $this->optimizedFabricServer();

        $subuser = User::factory()->create();
        \Pterodactyl\Models\Subuser::query()->create(['user_id' => $subuser->id, 'server_id' => $server->id, 'permissions' => ['control.console']]);
        $this->actingAs($subuser)->getJson("/api/client/servers/{$server->uuid}/dacatz/optimize")->assertNotFound();

        $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/dacatz/optimize/undo")->assertOk()
            ->assertJsonPath('status', 'undone')->assertJsonPath('added', []);
        $this->assertSame(self::STARTUP, $server->refresh()->startup);
        $this->assertArrayNotHasKey('mods/Chunky-Fabric-1.4.16.jar', $this->files->files);

        $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/dacatz/optimize", ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/dacatz/optimize/run")->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('enabled', true);

        $this->setExtension(Feature::AUTO_OPTIMIZE, false);
        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/dacatz/optimize")->assertNotFound();
    }

    public function testJvmFlagsLeaveNonJavaAndTinyServersAlone(): void
    {
        $this->assertNull(JvmFlags::apply('bash ./start.sh', 4096));
        $this->assertNull(JvmFlags::apply(self::STARTUP, 768));
        $this->assertSame(1536, JvmFlags::heapFor(2048 - 128));
        $big = (string) JvmFlags::apply('java -Xms128M -Xmx{{SERVER_MEMORY}}M -jar server.jar', 16384);
        $this->assertStringStartsWith('java -Xms14848M -Xmx14848M ', $big);
        $this->assertStringContainsString('-XX:G1HeapRegionSize=16M', $big);
        $this->assertStringNotContainsString('{{SERVER_MEMORY}}', $big);
        $this->assertStringEndsWith(' -jar server.jar', $big);
        $this->assertSame(5, ConfigTuner::simulationDistanceFor(100));
        $this->assertNull(ConfigTuner::simulationDistanceFor(0));
    }

    public function testAdminCanEditTheModList(): void
    {
        $admin = User::factory()->create(['root_admin' => true]);
        $this->actingAs($admin, 'web')->get('/admin/dacatz/optimize')->assertOk()->assertSee('ferrite-core');

        $this->actingAs($admin, 'web')->patch('/admin/dacatz/optimize', ['mods' => '{"fabric": ["lithium"], "forge": "nope"}', 'pregen_radius' => 0])
            ->assertSessionHasErrors('mods');

        $this->actingAs($admin, 'web')->patch('/admin/dacatz/optimize', [
            'mods' => '{"fabric": [{"slug": "lithium"}, "krypton"], "forge": []}',
            'pregen_radius' => 0,
            'jvm_flags' => '0',
            'default_on' => '1',
        ])->assertRedirect('/admin/dacatz/optimize');

        $settings = $this->app->make(\Pterodactyl\Dacatz\Optimize\OptimizeSettings::class);
        $this->assertSame(['lithium', 'krypton'], array_column($settings->modsFor('quilt'), 'slug'));
        $this->assertSame([], $settings->modsFor('neoforge'));
        $this->assertFalse($settings->jvmFlags());
        $this->assertSame(0, $settings->pregenRadius());
    }
}
