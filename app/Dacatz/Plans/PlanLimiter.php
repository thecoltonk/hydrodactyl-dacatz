<?php

namespace Pterodactyl\Dacatz\Plans;

use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Services\SelfService\PlanService;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Plan limit modes, checked on create, resize and start.
 *
 * Allocated: the limits of every server the user owns must fit the plan.
 * Concurrent: any number of servers; the RAM/CPU of the ones running at once
 * must fit, so starting one may need another stopped first.
 * Disk always counts allocated.
 *
 * Applies to everyone with a plan, admins included, whenever resource plans
 * are switched on for them.
 */
class PlanLimiter
{
    public function __construct(
        private PlanService $plans,
        private ServerStates $states,
        private ExtensionManager $extensions,
    ) {
    }

    /** The owner's plan, if plan limits apply to them. */
    public function planFor(?User $owner): ?UserPlan
    {
        if ($owner === null || !$this->extensions->allows(Feature::PLANS, $owner, $owner)) {
            return null;
        }

        return $this->plans->plan($owner);
    }

    public function assertCreate(UserPlan $plan, User $user, int $memory, int $cpu, int $disk): void
    {
        if (!$plan->isConcurrent()) {
            $this->plans->assertFits($plan, $user, $memory, $cpu, $disk);

            return;
        }

        $this->assertMinimums($memory, $cpu, $disk);
        $this->assertSingleServerFits($plan, $memory, $cpu);
        $this->assertDiskFits($plan, $user, $disk);
    }

    public function assertResize(UserPlan $plan, User $user, Server $server, int $memory, int $cpu, int $disk): void
    {
        if (!$plan->isConcurrent()) {
            $this->plans->assertFits($plan, $user, $memory, $cpu, $disk, $server);

            return;
        }

        $this->assertMinimums($memory, $cpu, $disk);
        $this->assertSingleServerFits($plan, $memory, $cpu);
        $this->assertDiskFits($plan, $user, $disk, $server);
        if ($this->states->isActive($server)) {
            $this->assertRunningFits($plan, $user, $server, $memory, $cpu, 'resize it');
        }
    }

    /**
     * Called before a start (or a restart of a stopped server).
     */
    public function assertStart(Server $server): void
    {
        $owner = $server->user;
        $plan = $this->planFor($owner);
        if ($plan === null || $this->states->isActive($server)) {
            return;
        }

        if (!$plan->isConcurrent()) {
            $used = $this->plans->usage($owner);
            foreach (['memory' => 'RAM', 'cpu' => 'CPU', 'disk' => 'storage'] as $key => $label) {
                if ($used[$key] > $plan->{$key}) {
                    throw new HttpException(409, sprintf(
                        'Your servers have %s %s allocated but your plan has %s. Shrink or delete a server before starting this one.',
                        self::format($key, $used[$key]),
                        $label,
                        self::format($key, $plan->{$key}),
                    ));
                }
            }

            return;
        }

        $used = $this->plans->usage($owner);
        if ($used['disk'] > $plan->disk) {
            throw new HttpException(409, sprintf(
                'Your servers have %s storage allocated but your plan has %s. Shrink or delete a server before starting this one.',
                self::format('disk', $used['disk']),
                self::format('disk', $plan->disk),
            ));
        }
        $this->assertRunningFits($plan, $owner, $server, $server->memory, $server->cpu, 'start it');
    }

    /**
     * RAM/CPU of the user's running servers, optionally leaving one out.
     *
     * @return array{memory: int, cpu: int, servers: int}
     */
    public function runningUsage(User $user, ?int $exceptServerId = null): array
    {
        $servers = Server::query()->with('node')->where('owner_id', $user->id)
            ->when($exceptServerId !== null, fn ($query) => $query->where('id', '!=', $exceptServerId))
            ->get();
        $running = $this->states->active($servers);

        return [
            'memory' => (int) $running->sum('memory'),
            'cpu' => (int) $running->sum('cpu'),
            'servers' => $running->count(),
        ];
    }

    private function assertRunningFits(UserPlan $plan, User $user, Server $server, int $memory, int $cpu, string $verb): void
    {
        $running = $this->runningUsage($user, $server->id);
        foreach (['memory' => ['RAM', $memory], 'cpu' => ['CPU', $cpu]] as $key => [$label, $wanted]) {
            $left = max(0, $plan->{$key} - $running[$key]);
            if ($wanted > $left) {
                throw new HttpException(409, sprintf(
                    'Stop something first: your running servers use %s of your %s %s, and this server needs %s to %s.',
                    self::format($key, $running[$key]),
                    self::format($key, $plan->{$key}),
                    $label,
                    self::format($key, $wanted),
                    $verb,
                ));
            }
        }
    }

    private function assertMinimums(int $memory, int $cpu, int $disk): void
    {
        if ($memory < PlanService::MIN_MEMORY || $cpu < PlanService::MIN_CPU || $disk < PlanService::MIN_DISK) {
            throw new HttpException(422, 'Servers need at least 0.5 GB RAM, 0.5 CPU cores and 1 GB of storage.');
        }
    }

    private function assertSingleServerFits(UserPlan $plan, int $memory, int $cpu): void
    {
        foreach (['memory' => ['RAM', $memory], 'cpu' => ['CPU', $cpu]] as $key => [$label, $wanted]) {
            if ($wanted > $plan->{$key}) {
                throw new HttpException(422, sprintf(
                    'One server can use at most your whole plan: %s %s, %s requested.',
                    self::format($key, $plan->{$key}),
                    $label,
                    self::format($key, $wanted),
                ));
            }
        }
    }

    private function assertDiskFits(UserPlan $plan, User $user, int $disk, ?Server $existing = null): void
    {
        $used = $this->plans->usage($user, $existing?->id);
        $left = max(0, $plan->disk - $used['disk']);
        if ($disk > $left) {
            throw new HttpException(422, sprintf(
                'Not enough storage left in your plan: %s available, %s requested.',
                self::format('disk', $left),
                self::format('disk', $disk),
            ));
        }
    }

    public static function format(string $key, int $value): string
    {
        return $key === 'cpu'
            ? rtrim(rtrim(number_format($value / 100, 2), '0'), '.') . ($value === 100 ? ' core' : ' cores')
            : PlanService::gb($value) . ' GB';
    }
}
