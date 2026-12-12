<?php

namespace Pterodactyl\Dacatz\BoxGuard;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Daemon\DaemonStatsRepository;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * What a node can really hold and what is committed to it.
 *
 * RAM: physical memory minus a reserve for the OS, Wings and the panel, with no
 * overcommit (a JVM keeps its whole heap, so overcommitting gets servers
 * OOM-killed). CPU: threads × 100% × an overcommit ratio, since CPU limits are
 * caps, not reservations.
 *
 * Committed: servers whose owner is on a concurrent plan count only while
 * running; every other server counts all the time (allocated).
 */
class NodeCapacity
{
    public function __construct(
        private BoxGuardSettings $settings,
        private ServerStates $states,
        private ExtensionManager $extensions,
    ) {
    }

    /**
     * Physical size of the node's machine. Daemon first (cached), then the
     * admin's per-node override, then the node's configured memory.
     *
     * @return array{memory_mb: int, threads: int|null, source: string}
     */
    public function physical(Node $node): array
    {
        $override = $this->settings->node($node->id);
        $reported = Cache::remember('dacatz:node-system:' . $node->id, 600, function () use ($node) {
            try {
                $data = app(DaemonStatsRepository::class)->setNode($node)->system();
                $system = (array) ($data['system'] ?? $data);

                return [
                    'memory_mb' => isset($system['memory_bytes']) ? (int) floor($system['memory_bytes'] / 1048576) : null,
                    'threads' => isset($system['cpu_threads']) ? (int) $system['cpu_threads'] : (isset($system['cpu_count']) ? (int) $system['cpu_count'] : null),
                ];
            } catch (\Throwable $exception) {
                Log::info('Box guard: could not read node system info', ['node' => $node->id, 'error' => $exception->getMessage()]);

                return ['memory_mb' => null, 'threads' => null];
            }
        });

        $memory = $override['memory_mb'] ?? $reported['memory_mb'] ?? null;
        $source = $override['memory_mb'] !== null ? 'override' : ($reported['memory_mb'] !== null ? 'daemon' : 'node');

        return [
            'memory_mb' => $memory ?? (int) $node->memory,
            'threads' => $override['threads'] ?? $reported['threads'] ?? null,
            'source' => $source,
        ];
    }

    /**
     * @return array{memory: int, cpu: int|null} memory in MiB, cpu in percent (null = unknown, not enforced)
     */
    public function caps(Node $node): array
    {
        $physical = $this->physical($node);

        return [
            'memory' => max(0, $physical['memory_mb'] - $this->settings->int('ram_reserve_mb')),
            'cpu' => $physical['threads'] === null ? null : (int) floor($physical['threads'] * 100 * $this->settings->number('cpu_ratio')),
        ];
    }

    public function countsAllocated(Server $server): bool
    {
        $owner = $server->user;
        if ($owner === null || !$this->extensions->allows(Feature::PLANS, $owner, $owner)) {
            return true;
        }
        $mode = UserPlan::query()->where('user_id', $owner->id)->value('limit_mode');

        return $mode !== UserPlan::MODE_CONCURRENT;
    }

    /**
     * RAM (MiB) and CPU (%) counted against the node, optionally leaving one server out.
     *
     * @return array{memory: int, cpu: int, servers: int}
     */
    public function committed(Node $node, ?int $exceptServerId = null): array
    {
        $servers = Server::query()->with(['user', 'node'])->where('node_id', $node->id)
            ->where('exclude_from_resource_calculation', false)
            ->when($exceptServerId !== null, fn ($query) => $query->where('id', '!=', $exceptServerId))
            ->get();

        $memory = 0;
        $cpu = 0;
        $count = 0;
        foreach ($servers as $server) {
            if (!$this->countsAllocated($server) && !$this->states->isActive($server)) {
                continue;
            }
            $memory += (int) $server->memory;
            $cpu += (int) $server->cpu;
            ++$count;
        }

        return ['memory' => $memory, 'cpu' => $cpu, 'servers' => $count];
    }

    /**
     * What's left on the node.
     *
     * @return array{memory: int, cpu: int|null, cap_memory: int, cap_cpu: int|null}
     */
    public function free(Node $node, ?int $exceptServerId = null): array
    {
        $caps = $this->caps($node);
        $committed = $this->committed($node, $exceptServerId);

        return [
            'memory' => max(0, $caps['memory'] - $committed['memory']),
            'cpu' => $caps['cpu'] === null ? null : max(0, $caps['cpu'] - $committed['cpu']),
            'cap_memory' => $caps['memory'],
            'cap_cpu' => $caps['cpu'],
        ];
    }
}
