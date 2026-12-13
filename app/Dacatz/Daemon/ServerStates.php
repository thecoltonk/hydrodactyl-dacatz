<?php

namespace Pterodactyl\Dacatz\Daemon;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/**
 * Which servers are running right now, and what they use, asked of each node's
 * daemon in one request per node and cached for a few seconds.
 *
 * A server the panel just started counts as running for a short while even if
 * the daemon hasn't caught up, so two quick starts can't both slip under a limit.
 */
class ServerStates
{
    /** Daemon states that hold their RAM. */
    public const ACTIVE = ['running', 'starting', 'stopping'];

    private const TTL = 10;

    private const JUST_STARTED_TTL = 45;

    private bool $bypassCache = false;

    /** @var array<int, array<string, array<string, mixed>>|null> node id => uuid => entry (per request) */
    private array $memo = [];

    /**
     * @return array<string, array{state: string, memory_bytes: int, memory_limit_bytes: int, cpu_absolute: float, disk_bytes: int, uptime: int}>|null
     *         null when the daemon can't be reached
     */
    public function forNode(Node $node, bool $fresh = false): ?array
    {
        if (!$fresh && array_key_exists($node->id, $this->memo)) {
            return $this->memo[$node->id];
        }

        $key = 'dacatz:node-states:' . $node->id;
        $states = $fresh || $this->bypassCache ? null : Cache::get($key);
        if (!is_array($states)) {
            try {
                $states = [];
                foreach (app(DaemonStatsRepository::class)->setNode($node)->servers() as $entry) {
                    $uuid = $entry['configuration']['uuid'] ?? $entry['uuid'] ?? null;
                    if (!is_string($uuid)) {
                        continue;
                    }
                    $usage = (array) ($entry['utilization'] ?? []);
                    $states[$uuid] = [
                        'state' => (string) ($entry['state'] ?? $usage['state'] ?? 'offline'),
                        'memory_bytes' => (int) ($usage['memory_bytes'] ?? 0),
                        'memory_limit_bytes' => (int) ($usage['memory_limit_bytes'] ?? 0),
                        'cpu_absolute' => (float) ($usage['cpu_absolute'] ?? 0),
                        'disk_bytes' => (int) ($usage['disk_bytes'] ?? 0),
                        'uptime' => (int) ($usage['uptime'] ?? 0),
                    ];
                }
                Cache::put($key, $states, self::TTL);
            } catch (\Throwable $exception) {
                Log::info('Could not read server states from node', ['node' => $node->id, 'error' => $exception->getMessage()]);
                $states = null;
            }
        }

        return $this->memo[$node->id] = $states;
    }

    public function state(Server $server): ?string
    {
        if (Cache::has(self::justStartedKey($server))) {
            return 'starting';
        }
        $node = $server->node;
        if ($node === null) {
            return null;
        }

        return ($this->forNode($node)[$server->uuid] ?? null)['state'] ?? null;
    }

    public function isActive(Server $server): bool
    {
        return in_array($this->state($server), self::ACTIVE, true);
    }

    /**
     * The servers in the list that are running (or starting/stopping).
     * Servers on unreachable nodes count as not running.
     *
     * @param Collection<int, Server> $servers
     *
     * @return Collection<int, Server>
     */
    public function active(Collection $servers): Collection
    {
        return $servers->filter(fn (Server $server) => $this->isActive($server))->values();
    }

    public function markStarted(Server $server): void
    {
        Cache::put(self::justStartedKey($server), true, self::JUST_STARTED_TTL);
    }

    public function forgetStarted(Server $server): void
    {
        Cache::forget(self::justStartedKey($server));
    }

    public function flush(): void
    {
        $this->memo = [];
    }

    /**
     * For the rest of this request, ask the daemons instead of the shared
     * cache (once per node). Start checks use this: a server that stopped a
     * few seconds ago may still be "stopping" in the cache and would count
     * as running (found by tests/e2e).
     */
    public function fresh(): void
    {
        if (!$this->bypassCache) {
            $this->bypassCache = true;
            $this->memo = [];
        }
    }

    private static function justStartedKey(Server $server): string
    {
        return 'dacatz:just-started:' . $server->id;
    }
}
