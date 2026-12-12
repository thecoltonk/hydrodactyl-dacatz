<?php

namespace Pterodactyl\Dacatz\BoxGuard;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Services\Discord\DiscordNotifier;

/**
 * Live monitoring, run every minute: totals every server's daemon stats on each
 * node, reads host CPU/RAM/steal, keeps the last two hours, and has Wisard post
 * when a node stays hot or one server sits at its limit for too long.
 */
class BoxMonitor
{
    /** Samples kept per node (one a minute). */
    public const KEEP = 120;

    public function __construct(
        private ServerStates $states,
        private NodeCapacity $capacity,
        private BoxGuardSettings $settings,
        private HostStats $host,
    ) {
    }

    /** @return array<int, array<string, mixed>> node id => latest sample */
    public function run(): array
    {
        $out = [];
        foreach (Node::query()->get() as $node) {
            try {
                $out[$node->id] = $this->sampleNode($node);
            } catch (\Throwable $exception) {
                Log::warning('Box monitor failed for node', ['node' => $node->id, 'error' => $exception->getMessage()]);
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public static function samples(int $nodeId): array
    {
        return (array) Cache::get(self::samplesKey($nodeId), []);
    }

    /** @return array<string, mixed> */
    public function sampleNode(Node $node): array
    {
        $states = $this->states->forNode($node, true);
        $physical = $this->capacity->physical($node);
        $now = now()->getTimestamp();

        $serverMemory = 0;
        $serverCpu = 0.0;
        $running = 0;
        foreach ($states ?? [] as $entry) {
            if (!in_array($entry['state'], ServerStates::ACTIVE, true)) {
                continue;
            }
            ++$running;
            $serverMemory += $entry['memory_bytes'];
            $serverCpu += $entry['cpu_absolute'];
        }

        $host = $this->hostStats($node, $physical, $serverMemory, $serverCpu);
        $sample = [
            't' => $now,
            'reachable' => $states !== null,
            'running' => $running,
            'servers_memory_mb' => (int) round($serverMemory / 1048576),
            'servers_cpu_percent' => round($serverCpu, 1),
            'cpu_percent' => $host['cpu_percent'],
            'ram_percent' => $host['ram_percent'],
            'steal_percent' => $host['steal_percent'],
            'source' => $host['source'],
        ];

        $samples = self::samples($node->id);
        $samples[] = $sample;
        Cache::put(self::samplesKey($node->id), array_slice($samples, -self::KEEP), 3 * 3600);

        if ($states !== null) {
            $this->checkHot($node, $sample);
            $this->checkMaxedServers($node, $states);
        }

        return $sample;
    }

    /**
     * @param array{memory_mb: int, threads: int|null} $physical
     *
     * @return array{cpu_percent: float|null, ram_percent: float|null, steal_percent: float|null, source: string}
     */
    private function hostStats(Node $node, array $physical, int $serverMemory, float $serverCpu): array
    {
        if ($this->settings->node($node->id)['local_host']) {
            $current = $this->host->sample();
            if ($current !== null) {
                $key = 'dacatz:box:proc:' . $node->id;
                $previous = Cache::get($key);
                Cache::put($key, $current, 600);
                if (is_array($previous)) {
                    return HostStats::rates($previous, $current) + ['source' => 'host'];
                }
            }
        }

        $utilization = $this->daemonUtilization($node);
        if ($utilization !== null) {
            return $utilization + ['steal_percent' => null, 'source' => 'daemon'];
        }

        // Fall back to what the servers themselves use.
        return [
            'cpu_percent' => $physical['threads'] ? round($serverCpu / $physical['threads'], 1) : null,
            'ram_percent' => $physical['memory_mb'] > 0 ? round(100 * $serverMemory / 1048576 / $physical['memory_mb'], 1) : null,
            'steal_percent' => null,
            'source' => 'servers',
        ];
    }

    /**
     * Daemons that expose /api/system/utilization (Pelican-style Wings).
     * Remembered as unsupported for an hour after a failure.
     *
     * @return array{cpu_percent: float|null, ram_percent: float|null}|null
     */
    private function daemonUtilization(Node $node): ?array
    {
        $flag = 'dacatz:box:no-utilization:' . $node->id;
        if (Cache::has($flag)) {
            return null;
        }
        try {
            $response = app(\Pterodactyl\Dacatz\Daemon\DaemonStatsRepository::class)->setNode($node)
                ->getHttpClient()->get('/api/system/utilization');
            $data = json_decode($response->getBody()->__toString(), true);
            if (!is_array($data) || !isset($data['cpu_percent'])) {
                throw new \RuntimeException('no utilization data');
            }

            return [
                'cpu_percent' => round((float) $data['cpu_percent'], 1),
                'ram_percent' => !empty($data['memory_total']) ? round(100 * ((float) ($data['memory_used'] ?? 0)) / (float) $data['memory_total'], 1) : null,
            ];
        } catch (\Throwable) {
            Cache::put($flag, true, 3600);

            return null;
        }
    }

    /** @param array<string, mixed> $sample */
    private function checkHot(Node $node, array $sample): void
    {
        $reasons = [];
        if ($sample['cpu_percent'] !== null && $sample['cpu_percent'] >= $this->settings->number('hot_cpu_percent')) {
            $reasons[] = 'CPU ' . $sample['cpu_percent'] . '%';
        }
        if ($sample['ram_percent'] !== null && $sample['ram_percent'] >= $this->settings->number('hot_ram_percent')) {
            $reasons[] = 'RAM ' . $sample['ram_percent'] . '%';
        }
        if ($sample['steal_percent'] !== null && $sample['steal_percent'] >= $this->settings->number('hot_steal_percent')) {
            $reasons[] = 'CPU steal ' . $sample['steal_percent'] . '%';
        }

        $sinceKey = 'dacatz:box:hot-since:' . $node->id;
        $alertedKey = 'dacatz:box:hot-alerted:' . $node->id;
        if ($reasons === []) {
            Cache::forget($sinceKey);
            if (Cache::pull($alertedKey)) {
                $this->post([
                    'title' => 'Machine back to normal',
                    'color' => DiscordNotifier::GREEN,
                    'description' => '**' . DiscordNotifier::escape($node->name) . '** has cooled down.',
                ]);
            }

            return;
        }

        $since = (int) Cache::get($sinceKey, 0);
        if ($since === 0) {
            Cache::put($sinceKey, $since = $sample['t'], 6 * 3600);
        }
        $minutes = $this->settings->int('hot_minutes');
        if ($sample['t'] - $since < $minutes * 60 - 5 || Cache::has($alertedKey)) {
            return;
        }

        Cache::put($alertedKey, true, $this->settings->int('alert_cooldown_minutes') * 60);
        $fields = [
            ['name' => 'Running', 'value' => '`' . $sample['running'] . ' servers`', 'inline' => true],
            ['name' => 'Servers use', 'value' => '`' . round($sample['servers_memory_mb'] / 1024, 1) . ' GB RAM`', 'inline' => true],
        ];
        if ($sample['steal_percent'] !== null) {
            $fields[] = ['name' => 'Steal', 'value' => '`' . $sample['steal_percent'] . '%`', 'inline' => true];
        }
        $this->post([
            'title' => 'Machine running hot',
            'color' => DiscordNotifier::RED,
            'description' => sprintf('**%s** has been over the limit for %d+ minutes: %s.', DiscordNotifier::escape($node->name), $minutes, implode(', ', $reasons))
                . ($sample['steal_percent'] !== null && $sample['steal_percent'] >= $this->settings->number('hot_steal_percent')
                    ? ' High steal means the host provider is short on CPU, not this panel.'
                    : ''),
            'fields' => $fields,
        ]);
    }

    /** @param array<string, array<string, mixed>> $states */
    private function checkMaxedServers(Node $node, array $states): void
    {
        $threshold = $this->settings->number('maxed_percent') / 100;
        $minutes = $this->settings->int('maxed_minutes');
        $now = now()->getTimestamp();
        $servers = Server::query()->with('user')->where('node_id', $node->id)->get()->keyBy('uuid');

        foreach ($servers as $uuid => $server) {
            $entry = $states[$uuid] ?? null;
            $sinceKey = 'dacatz:box:maxed-since:' . $server->id;
            $maxed = null;
            if ($entry !== null && in_array($entry['state'], ServerStates::ACTIVE, true)) {
                if ($server->cpu > 0 && $entry['cpu_absolute'] >= $server->cpu * $threshold) {
                    $maxed = 'CPU at ' . round($entry['cpu_absolute']) . '% of its ' . $server->cpu . '% limit';
                } elseif ($this->settings->maxedMemory() && $entry['memory_limit_bytes'] > 0 && $entry['memory_bytes'] >= $entry['memory_limit_bytes'] * $threshold) {
                    $maxed = 'RAM at ' . round(100 * $entry['memory_bytes'] / $entry['memory_limit_bytes']) . '% of its limit';
                }
            }
            if ($maxed === null) {
                Cache::forget($sinceKey);
                continue;
            }

            $since = (int) Cache::get($sinceKey, 0);
            if ($since === 0) {
                Cache::put($sinceKey, $since = $now, 6 * 3600);
            }
            $alertedKey = 'dacatz:box:maxed-alerted:' . $server->id;
            if ($now - $since < $minutes * 60 - 5 || Cache::has($alertedKey)) {
                continue;
            }
            Cache::put($alertedKey, true, $this->settings->int('alert_cooldown_minutes') * 60);

            $this->post([
                'author' => ['name' => mb_strimwidth($server->name, 0, 100, '…'), 'url' => url('/server/' . $server->uuidShort)],
                'title' => 'Server maxed out',
                'color' => DiscordNotifier::AMBER,
                'description' => sprintf('%s for %d+ minutes on **%s**. Give it more, or look for lag machines and big farms.', $maxed, $minutes, DiscordNotifier::escape($node->name)),
                'fields' => [['name' => 'Owner', 'value' => '`' . ($server->user?->username ?? 'unknown') . '`', 'inline' => true]],
            ], $this->settings->dmOwners() ? $server->user : null);
        }
    }

    private function post(array $embed, ?\Pterodactyl\Models\User $dm = null): void
    {
        if (!DiscordNotifier::enabled()) {
            return;
        }
        DiscordNotifier::send($embed, $dm);
    }

    private static function samplesKey(int $nodeId): string
    {
        return 'dacatz:box:samples:' . $nodeId;
    }
}
