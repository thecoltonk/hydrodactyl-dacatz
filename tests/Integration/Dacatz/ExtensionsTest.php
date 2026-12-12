<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\User;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

class ExtensionsTest extends DacatzTestCase
{
    public function testFreshInstallHasEverythingOff(): void
    {
        $rows = DB::table('dacatz_extensions')->pluck('enabled', 'key')->all();

        $this->assertEqualsCanonicalizing(Feature::keys(), array_keys($rows));
        $this->assertSame([], array_filter($rows));
    }

    public function testDisabledServerFeatureReturns404(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user)->getJson("/api/client/servers/$server->uuid/modpacks/status")->assertNotFound();

        $this->setExtension(Feature::MODPACKS, true);
        $this->actingAs($user)->getJson("/api/client/servers/$server->uuid/modpacks/status")
            ->assertOk()
            ->assertJsonPath('operation', null);
    }

    public function testPlayersRoutesAre404WhenOff(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user)->getJson("/api/client/servers/$server->uuid/players/lists")->assertNotFound();
    }

    public function testAccountFeatureFollowsPlanScope(): void
    {
        /** @var User $omar */
        $omar = User::factory()->create();
        /** @var User $other */
        $other = User::factory()->create();
        $omarPlan = $this->givePlan($omar);
        $this->givePlan($other);

        $this->setExtension(Feature::PLANS, true, 'plans', [$omarPlan->id]);

        $this->actingAs($omar)->getJson('/api/client/account/plan')->assertOk()->assertJsonPath('plan.memory', 16384);
        $this->actingAs($other)->getJson('/api/client/account/plan')->assertNotFound();

        $this->setExtension(Feature::PLANS, true);
        $this->actingAs($other)->getJson('/api/client/account/plan')->assertOk();
    }

    public function testServerFeatureUsesOwnerPlanForSubusers(): void
    {
        [$subuser, $server] = $this->generateTestAccount(['modpack.read']);
        $ownerPlan = $this->givePlan($server->user);

        $this->setExtension(Feature::MODPACKS, true, 'plans', [$ownerPlan->id]);
        $manager = $this->app->make(ExtensionManager::class);

        $this->assertTrue($manager->allowsForServer(Feature::MODPACKS, $server, $subuser));
        $this->assertContains(Feature::MODPACKS, $manager->availableForServer($server, $subuser));

        $this->setExtension(Feature::MODPACKS, true, 'plans', []);
        $this->assertFalse($manager->allowsForServer(Feature::MODPACKS, $server->refresh(), $subuser));
    }

    public function testAdminsGetEnabledFeaturesWhateverTheScope(): void
    {
        /** @var User $admin */
        $admin = User::factory()->create(['root_admin' => true]);
        [, $server] = $this->generateTestAccount();

        $this->setExtension(Feature::MODPACKS, true, 'plans', []);
        $this->actingAs($admin)->getJson("/api/client/servers/$server->uuid/modpacks/status")->assertOk();

        $this->setExtension(Feature::MODPACKS, false);
        $this->actingAs($admin)->getJson("/api/client/servers/$server->uuid/modpacks/status")->assertNotFound();
    }

    public function testServerPayloadListsExtensions(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->setExtension(Feature::PLAYERS, true);

        $this->actingAs($user)->getJson("/api/client/servers/wings/$server->uuid")
            ->assertOk()
            ->assertJsonPath('attributes.dacatz_extensions', [Feature::PLAYERS]);
    }

    public function testWholePanelFeaturesIgnorePlanScope(): void
    {
        $this->setExtension(Feature::WISARD, true, 'plans', []);

        $this->assertTrue($this->app->make(ExtensionManager::class)->allows(Feature::WISARD, User::factory()->create()));
    }

    public function testAdminCanSaveExtensions(): void
    {
        /** @var User $admin */
        $admin = User::factory()->create(['root_admin' => true]);
        $plan = $this->givePlan($admin);

        $this->actingAs($admin)->get('/admin/dacatz/extensions')->assertOk()->assertSee('Player manager');

        $this->actingAs($admin)->patch('/admin/dacatz/extensions', [
            'extensions' => [
                'players' => ['enabled' => '1', 'scope' => 'plans', 'plans' => [$plan->id]],
                'cord' => ['enabled' => '0', 'scope' => 'everyone'],
            ],
        ])->assertRedirect('/admin/dacatz/extensions');

        $state = $this->app->make(ExtensionManager::class)->all();
        $this->assertTrue($state['players']['enabled']);
        $this->assertSame('plans', $state['players']['scope']);
        $this->assertSame([$plan->id], $state['players']['plans']);
        $this->assertFalse($state['cord']['enabled']);
    }
}
