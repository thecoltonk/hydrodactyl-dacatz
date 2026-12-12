<?php

namespace Pterodactyl\Dacatz\Extensions;

use Illuminate\Database\QueryException;
use Pterodactyl\Dacatz\Models\Extension;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Models\UserPlan;

/**
 * Answers "is this addition on for this user / server?".
 *
 * A feature is available when it is switched on and either its scope is
 * "everyone", or the subject's plan is one of the plans picked for it. Root
 * admins acting on something get every feature that is switched on, whatever
 * its scope. For server features the subject is the server's owner, so
 * subusers see what the owner's plan allows.
 *
 * State is loaded once per request (it's a handful of rows).
 */
class ExtensionManager
{
    /** @var array<string, array{enabled: bool, scope: string, plans: int[]}>|null */
    private ?array $state = null;

    /** @var array<int, int|null> user id => plan id */
    private array $planIds = [];

    public function enabled(string $key): bool
    {
        return $this->state()[$key]['enabled'] ?? false;
    }

    /**
     * @param User|null $subject whose plan decides access (server owner, or the user themself)
     * @param User|null $actor who is asking; root admins skip the plan check
     */
    public function allows(string $key, ?User $subject, ?User $actor = null): bool
    {
        $row = $this->state()[$key] ?? null;
        if ($row === null || !$row['enabled']) {
            return false;
        }
        if ($row['scope'] !== Extension::SCOPE_PLANS || !Feature::perPlan($key)) {
            return true;
        }
        if ($actor?->root_admin) {
            return true;
        }
        if ($subject === null) {
            return false;
        }
        $planId = $this->planId($subject);

        return $planId !== null && in_array($planId, $row['plans'], true);
    }

    public function allowsForServer(string $key, Server $server, ?User $actor = null): bool
    {
        return $this->allows($key, $server->user, $actor);
    }

    /** @return string[] features available to this user for their own account */
    public function availableForUser(User $user): array
    {
        return array_values(array_filter(Feature::keys(), fn (string $key) => $this->allows($key, $user, $user)));
    }

    /** @return string[] features available on this server for this viewer */
    public function availableForServer(Server $server, ?User $viewer): array
    {
        return array_values(array_filter(Feature::keys(), fn (string $key) => $this->allowsForServer($key, $server, $viewer)));
    }

    /**
     * Rows for the admin page, in catalogue order.
     *
     * @return array<string, array{enabled: bool, scope: string, plans: int[]}>
     */
    public function all(): array
    {
        $state = $this->state();
        $out = [];
        foreach (Feature::keys() as $key) {
            $out[$key] = $state[$key] ?? ['enabled' => false, 'scope' => Extension::SCOPE_EVERYONE, 'plans' => []];
        }

        return $out;
    }

    /**
     * @param int[] $plans
     */
    public function save(string $key, bool $enabled, string $scope, array $plans): void
    {
        if (!Feature::exists($key)) {
            throw new \InvalidArgumentException("Unknown extension: $key");
        }
        if (!Feature::perPlan($key)) {
            $scope = Extension::SCOPE_EVERYONE;
            $plans = [];
        }
        $extension = Extension::query()->updateOrCreate(['key' => $key], ['enabled' => $enabled, 'scope' => $scope]);
        $extension->plans()->sync(array_values(array_unique(array_map('intval', $plans))));
        $this->flush();
    }

    public function flush(): void
    {
        $this->state = null;
        $this->planIds = [];
    }

    private function planId(User $user): ?int
    {
        if (!array_key_exists($user->id, $this->planIds)) {
            $this->planIds[$user->id] = UserPlan::query()->where('user_id', $user->id)->value('id');
        }

        return $this->planIds[$user->id] === null ? null : (int) $this->planIds[$user->id];
    }

    /** @return array<string, array{enabled: bool, scope: string, plans: int[]}> */
    private function state(): array
    {
        if ($this->state !== null) {
            return $this->state;
        }

        try {
            $state = [];
            foreach (Extension::query()->with('plans:id')->get() as $row) {
                $state[$row->key] = [
                    'enabled' => (bool) $row->enabled,
                    'scope' => (string) $row->scope,
                    'plans' => $row->plans->pluck('id')->map(fn ($id) => (int) $id)->all(),
                ];
            }
        } catch (QueryException) {
            // Before migrations have run (installer, first boot): everything off.
            $state = [];
        }

        return $this->state = $state;
    }
}
