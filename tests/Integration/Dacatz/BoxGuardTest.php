<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\BoxGuard\BoxGuard;
use Pterodactyl\Dacatz\Power\StartGuard;
use Pterodactyl\Dacatz\BoxGuard\HostStats;
use Pterodactyl\Dacatz\BoxGuard\BoxMonitor;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\BoxGuard\NodeCapacity;
use Pterodactyl\Jobs\Discord\SendDiscordMessage;
use Pterodactyl\Dacatz\BoxGuard\BoxGuardSettings;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BoxGuardTest extends DacatzTestCase
{
    private FakeServerStates $states;

    private Node $node;

    public function setUp(): void
    {
        parent::setUp();

        $this->setExtension(Feature::BOX_GUARD, true);
        $this->states = $this->fakeStates();
        $this->app->forgetInstance(NodeCapacity::class);
        $this->app->forgetInstance(BoxGuard::class);

        $this->node = Node::factory()->create(['location_id' => \Pterodactyl\Models\Location::factory()->create()->id, 'memory' => 1024]);
        // A 16 GB, 4-thread machine; 3 GB reserve -> 13 GB RAM cap, 12 cores CPU cap.
        $this->app->make(BoxGuardSettings::class)->save([
            'ram_reserve_mb' => 3072,
            'cpu_ratio' => 3,
            'nodes' => [(string) $this->node->id => ['memory_mb' => 16384, 'threads' => 4, 'local_host' => false]],
        ]);
    }

    protected function tearDown(): void
    {
        \Pterodactyl\Models\Setting::query()->where('key', 'like', 'settings::dacatz:%')->delete();
        Cache::flush();

        parent::tearDown();
    }

    private function serverOnNode(array $attributes = []): Server
    {
        return $this->createServerModel(array_merge(['node_id' => $this->node->id, 'memory' => 4096, 'cpu' => 200], $attributes));
    }

    public function testCapsComeFromMachineMinusReserve(): void
    {
        $caps = $this->app->make(NodeCapacity::class)->caps($this->node);

        $this->assertSame(13312, $caps['memory']);
        $this->assertSame(1200, $caps['cpu']);
    }

    public function testStartRefusedWhenRamWouldOvercommit(): void
    {
        $this->serverOnNode(['memory' => 6144]);
        $this->serverOnNode(['memory' => 6144]);
        $third = $this->serverOnNode(['memory' => 2048]);

        // 12 GB committed by the others (allocated: all count) + 2 GB > 13 GB.
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('only has 1 GB RAM free');
        $this->app->make(StartGuard::class)->beforeSignal($third, 'start');
    }

    public function testCpuMayOvercommitUpToTheRatio(): void
    {
        $this->serverOnNode(['memory' => 1024, 'cpu' => 400]);
        $this->serverOnNode(['memory' => 1024, 'cpu' => 400]);
        $ok = $this->serverOnNode(['memory' => 1024, 'cpu' => 400]); // 12 cores of 4 threads x3: fits exactly

        $this->app->make(StartGuard::class)->beforeSignal($ok, 'start');

        $over = $this->serverOnNode(['memory' => 1024, 'cpu' => 50]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('of CPU left to hand out');
        $this->app->make(StartGuard::class)->beforeSignal($over, 'start');
    }

    public function testConcurrentPlanServersOnlyCountWhileRunning(): void
    {
        $this->setExtension(Feature::PLANS, true);
        /** @var User $owner */
        $owner = User::factory()->create();
        $this->givePlan($owner, ['memory' => 65536, 'cpu' => 3200, 'disk' => 1048576, 'limit_mode' => UserPlan::MODE_CONCURRENT]);
        $a = $this->serverOnNode(['owner_id' => $owner->id, 'memory' => 8192]);
        $b = $this->serverOnNode(['owner_id' => $owner->id, 'memory' => 8192]);

        $capacity = $this->app->make(NodeCapacity::class);
        $this->assertSame(0, $capacity->committed($this->node)['memory']);

        $this->states->running($a);
        $capacity = $this->app->make(NodeCapacity::class);
        $this->assertSame(8192, $capacity->committed($this->node)['memory']);

        $this->expectException(HttpException::class);
        $this->app->make(StartGuard::class)->beforeSignal($b, 'start');
    }

    public function testResizeCannotGrowPastTheMachine(): void
    {
        $this->serverOnNode(['memory' => 8192]);
        $server = $this->serverOnNode(['memory' => 2048]);
        $guard = $this->app->make(BoxGuard::class);

        $guard->assertResize($server, 1024, 100); // shrinking is fine
        $guard->assertResize($server, 5120, 200); // 8 + 5 = 13 GB fits

        $this->expectException(HttpException::class);
        $guard->assertResize($server, 6144, 200);
    }

    public function testCreateFitsPicksTheReason(): void
    {
        $this->serverOnNode(['memory' => 12288]);
        $guard = $this->app->make(BoxGuard::class);

        $this->assertNull($guard->createFits($this->node, null, 1024, 100));
        $this->assertStringContainsString('only has 1 GB RAM free', (string) $guard->createFits($this->node, null, 2048, 100));
    }

    public function testNothingIsEnforcedWhenSwitchedOff(): void
    {
        $this->serverOnNode(['memory' => 13312]);
        $server = $this->serverOnNode(['memory' => 4096]);
        $this->setExtension(Feature::BOX_GUARD, false);

        $this->app->make(StartGuard::class)->beforeSignal($server, 'start');
        $this->assertNull($this->app->make(BoxGuard::class)->createFits($this->node, null, 99999, 9999));
    }

    public function testServerBoxEndpoint(): void
    {
        $this->serverOnNode(['memory' => 8192]);
        [$user, $server] = [User::factory()->create(), null];
        $server = $this->serverOnNode(['owner_id' => $user->id, 'memory' => 2048]);

        $this->actingAs($user)->getJson("/api/client/servers/$server->uuid/dacatz/box")
            ->assertOk()
            ->assertJsonPath('box.memory', 13312 - 8192)
            ->assertJsonPath('box.cap_cpu', 1200);
    }

    public function testHostStatsRates(): void
    {
        $previous = ['cpu' => [100, 0, 100, 700, 0, 0, 0, 100]];
        $current = ['cpu' => [200, 0, 200, 800, 0, 0, 0, 200], 'mem_total_kb' => 1000, 'mem_available_kb' => 250];

        $rates = HostStats::rates($previous, $current);
        $this->assertSame(75.0, $rates['cpu_percent']);
        $this->assertSame(25.0, $rates['steal_percent']);
        $this->assertSame(75.0, $rates['ram_percent']);
    }

    public function testHostStatsReadsProc(): void
    {
        $dir = sys_get_temp_dir() . '/dacatz-proc-' . uniqid();
        mkdir($dir);
        file_put_contents("$dir/stat", "cpu  10 0 10 80 0 0 0 5 0 0\ncpu0 1 2 3\n");
        file_put_contents("$dir/meminfo", "MemTotal:       16000000 kB\nMemFree: 1 kB\nMemAvailable:    4000000 kB\n");

        $sample = (new HostStats($dir))->sample();
        $this->assertSame([10, 0, 10, 80, 0, 0, 0, 5], $sample['cpu']);
        $this->assertSame(4000000, $sample['mem_available_kb']);

        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }

    public function testMonitorAlertsOnceWhenAServerStaysMaxed(): void
    {
        $server = $this->serverOnNode(['cpu' => 200]);

        Bus::fake([SendDiscordMessage::class]);
        config(['hydrodactyl.discord.enabled' => true, 'hydrodactyl.discord.bot_token' => str_repeat('x', 60), 'hydrodactyl.discord.channel_id' => '123456789012345678']);
        $this->setExtension(Feature::WISARD, true);
        $this->app->make(BoxGuardSettings::class)->save(['maxed_minutes' => 1, 'maxed_percent' => 95]);
        $this->states->nodes[$this->node->id] = [$server->uuid => [
            'state' => 'running', 'memory_bytes' => 1, 'memory_limit_bytes' => 4 << 30, 'cpu_absolute' => 199.0, 'disk_bytes' => 0, 'uptime' => 1,
        ]];
        $monitor = $this->app->make(BoxMonitor::class);

        $this->travelTo(now());
        $monitor->sampleNode($this->node);
        Bus::assertNotDispatched(SendDiscordMessage::class);

        $this->travel(61)->seconds();
        $monitor->sampleNode($this->node);
        $this->travel(61)->seconds();
        $monitor->sampleNode($this->node);

        Bus::assertDispatchedTimes(SendDiscordMessage::class, 1);
        $this->assertCount(3, BoxMonitor::samples($this->node->id));
    }

    public function testMonitorAlertsWhenTheMachineStaysHotAndWhenItCools(): void
    {
        $server = $this->serverOnNode(['cpu' => 400]);
        Bus::fake([SendDiscordMessage::class]);
        config(['hydrodactyl.discord.enabled' => true, 'hydrodactyl.discord.bot_token' => str_repeat('x', 60), 'hydrodactyl.discord.channel_id' => '123456789012345678']);
        $this->setExtension(Feature::WISARD, true);
        $this->app->make(BoxGuardSettings::class)->save(['hot_minutes' => 2, 'hot_cpu_percent' => 90, 'maxed_minutes' => 240]);
        $hot = [$server->uuid => ['state' => 'running', 'memory_bytes' => 1, 'memory_limit_bytes' => 0, 'cpu_absolute' => 380.0, 'disk_bytes' => 0, 'uptime' => 1]];
        $monitor = $this->app->make(BoxMonitor::class);

        $this->travelTo(now());
        foreach ([0, 61, 61] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->states->nodes[$this->node->id] = $hot;
            $sample = $monitor->sampleNode($this->node);
        }
        $this->assertSame(95.0, $sample['cpu_percent']); // 380% of 4 threads, from the servers' own stats
        Bus::assertDispatchedTimes(SendDiscordMessage::class, 1);

        $this->travel(61)->seconds();
        $this->states->nodes[$this->node->id] = [];
        $monitor->sampleNode($this->node);
        Bus::assertDispatchedTimes(SendDiscordMessage::class, 2);
    }

    public function testAdminPageRendersAndSaves(): void
    {
        /** @var User $admin */
        $admin = User::factory()->create(['root_admin' => true]);

        $this->actingAs($admin)->get('/admin/dacatz/box-guard')->assertOk()->assertSee($this->node->name);

        $this->actingAs($admin)->patch('/admin/dacatz/box-guard', [
            'ram_reserve_gb' => '4',
            'cpu_ratio' => '2',
            'hot_cpu_percent' => 85, 'hot_ram_percent' => 90, 'hot_steal_percent' => 15, 'hot_minutes' => 5,
            'maxed_percent' => 95, 'maxed_minutes' => 10, 'alert_cooldown_minutes' => 30,
            'dm_owners' => '0',
            'nodes' => [$this->node->id => ['memory_gb' => '32', 'threads' => '8', 'local_host' => '1']],
        ])->assertRedirect('/admin/dacatz/box-guard');

        $settings = new BoxGuardSettings($this->app->make(\Pterodactyl\Contracts\Repository\SettingsRepositoryInterface::class));
        $this->assertSame(4096, $settings->int('ram_reserve_mb'));
        $this->assertSame(2.0, $settings->number('cpu_ratio'));
        $this->assertFalse($settings->dmOwners());
        $this->assertSame(['memory_mb' => 32768, 'threads' => 8, 'local_host' => true], $settings->node($this->node->id));
    }
}
