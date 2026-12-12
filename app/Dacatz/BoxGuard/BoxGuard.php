<?php

namespace Pterodactyl\Dacatz\BoxGuard;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Dacatz\Power\GuardsStarts;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Allocation guard: refuses creates, resizes and starts that would put more on
 * a node than its machine can hold (see NodeCapacity). Stock Pterodactyl only
 * checks RAM and disk against the admin's node over-allocation; this adds a
 * hard RAM cap from the real machine and a CPU cap.
 */
class BoxGuard implements GuardsStarts
{
    public function __construct(private NodeCapacity $capacity, private ExtensionManager $extensions)
    {
    }

    public function enabled(): bool
    {
        return $this->extensions->enabled(Feature::BOX_GUARD);
    }

    /**
     * Whether a new server of this size fits on the node for this owner. A server
     * on a concurrent plan only has to be able to fit by itself; it's counted
     * when it starts.
     */
    public function createFits(Node $node, ?User $owner, int $memory, int $cpu): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $concurrent = $this->ownerIsConcurrent($owner);
        $free = $concurrent ? $this->capsAsFree($node) : $this->capacity->free($node);

        return $this->reason($node, $free, $memory, $cpu, $concurrent ? 'run a server that big' : 'fit a new server');
    }

    public function assertResize(Server $server, int $memory, int $cpu): void
    {
        if (!$this->enabled() || $server->node === null) {
            return;
        }
        $counted = $this->capacity->countsAllocated($server) || app(\Pterodactyl\Dacatz\Daemon\ServerStates::class)->isActive($server);
        $free = $counted ? $this->capacity->free($server->node, $server->id) : $this->capsAsFree($server->node);
        // Shrinking is always fine.
        if ($memory <= $server->memory && $cpu <= $server->cpu) {
            return;
        }
        $reason = $this->reason($server->node, $free, $memory, $cpu, 'resize it');
        if ($reason !== null) {
            throw new HttpException(422, $reason);
        }
    }

    public function guards(Server $server): bool
    {
        return $this->enabled();
    }

    /** Start check. */
    public function __invoke(Server $server): void
    {
        if (!$this->enabled() || $server->node === null) {
            return;
        }
        $reason = $this->reason($server->node, $this->capacity->free($server->node, $server->id), (int) $server->memory, (int) $server->cpu, 'start it');
        if ($reason !== null) {
            throw new HttpException(409, $reason);
        }
    }

    /**
     * Free capacity for the server's node, for the create/resize screens.
     *
     * @return array{memory: int, cpu: int|null, cap_memory: int, cap_cpu: int|null}|null
     */
    public function freeFor(Server $server): ?array
    {
        if (!$this->enabled() || $server->node === null) {
            return null;
        }
        $counted = $this->capacity->countsAllocated($server) || app(\Pterodactyl\Dacatz\Daemon\ServerStates::class)->isActive($server);

        return $counted ? $this->capacity->free($server->node, $server->id) : $this->capsAsFree($server->node);
    }

    /**
     * The roomiest node a user could create on, for the create screen.
     *
     * @return array{memory: int, cpu: int|null, cap_memory: int, cap_cpu: int|null}|null
     */
    public function bestFreeForCreate(?User $owner): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $best = null;
        foreach (Node::query()->where('public', true)->where('maintenance_mode', false)->get() as $node) {
            $free = $this->ownerIsConcurrent($owner) ? $this->capsAsFree($node) : $this->capacity->free($node);
            if ($best === null || $free['memory'] > $best['memory']) {
                $best = $free;
            }
        }

        return $best;
    }

    private function ownerIsConcurrent(?User $owner): bool
    {
        return app(PlanLimiter::class)->planFor($owner)?->limit_mode === UserPlan::MODE_CONCURRENT;
    }

    /** @return array{memory: int, cpu: int|null, cap_memory: int, cap_cpu: int|null} */
    private function capsAsFree(Node $node): array
    {
        $caps = $this->capacity->caps($node);

        return ['memory' => $caps['memory'], 'cpu' => $caps['cpu'], 'cap_memory' => $caps['memory'], 'cap_cpu' => $caps['cpu']];
    }

    /** @param array{memory: int, cpu: int|null} $free */
    private function reason(Node $node, array $free, int $memory, int $cpu, string $verb): ?string
    {
        if ($memory > $free['memory']) {
            return sprintf(
                'The machine this server runs on (%s) only has %s RAM free, and it needs %s to %s. RAM is never overcommitted, so stop or shrink something on that machine first.',
                $node->name,
                PlanLimiter::format('memory', $free['memory']),
                PlanLimiter::format('memory', $memory),
                $verb,
            );
        }
        if ($free['cpu'] !== null && $cpu > $free['cpu']) {
            return sprintf(
                'The machine this server runs on (%s) only has %s of CPU left to hand out, and it needs %s to %s.',
                $node->name,
                PlanLimiter::format('cpu', $free['cpu']),
                PlanLimiter::format('cpu', $cpu),
                $verb,
            );
        }

        return null;
    }
}
