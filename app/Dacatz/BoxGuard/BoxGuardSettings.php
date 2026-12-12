<?php

namespace Pterodactyl\Dacatz\BoxGuard;

use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Box guard and monitoring settings, kept in the panel's settings table under
 * settings::dacatz:box_guard:*.
 */
class BoxGuardSettings
{
    public const PREFIX = 'settings::dacatz:box_guard:';

    /** key => [default, min, max] */
    public const NUMBERS = [
        // Allocation guard
        'ram_reserve_mb' => [3072, 0, 1048576],
        'cpu_ratio' => [3.0, 1.0, 20.0],
        // Monitoring
        'hot_cpu_percent' => [90, 10, 100],
        'hot_ram_percent' => [90, 10, 100],
        'hot_steal_percent' => [10, 1, 100],
        'hot_minutes' => [10, 1, 120],
        'maxed_percent' => [95, 50, 100],
        'maxed_minutes' => [15, 1, 240],
        'alert_cooldown_minutes' => [60, 5, 1440],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    public function number(string $key): float
    {
        [$default, $min, $max] = self::NUMBERS[$key];
        $value = $this->raw($key);
        $value = is_numeric($value) ? (float) $value : (float) $default;

        return max($min, min($max, $value));
    }

    public function int(string $key): int
    {
        return (int) round($this->number($key));
    }

    public function dmOwners(): bool
    {
        return $this->raw('dm_owners') !== 'false';
    }

    /** Also alert on servers sitting at their RAM limit (off by default: a JVM keeps its heap). */
    public function maxedMemory(): bool
    {
        return $this->raw('maxed_memory') === 'true';
    }

    /**
     * Per-node overrides: physical memory (MiB) and CPU threads when the daemon
     * can't report them, and whether the panel runs on that machine (so host
     * CPU, RAM and steal time can be read from /proc).
     *
     * @return array{memory_mb: int|null, threads: int|null, local_host: bool}
     */
    public function node(int $nodeId): array
    {
        $all = json_decode((string) $this->raw('nodes'), true);
        $row = is_array($all) ? ($all[(string) $nodeId] ?? []) : [];

        return [
            'memory_mb' => isset($row['memory_mb']) && (int) $row['memory_mb'] > 0 ? (int) $row['memory_mb'] : null,
            'threads' => isset($row['threads']) && (int) $row['threads'] > 0 ? (int) $row['threads'] : null,
            'local_host' => (bool) ($row['local_host'] ?? false),
        ];
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        foreach (array_keys(self::NUMBERS) as $key) {
            if (array_key_exists($key, $values)) {
                $this->settings->set(self::PREFIX . $key, (string) $values[$key]);
            }
        }
        foreach (['dm_owners', 'maxed_memory'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $this->settings->set(self::PREFIX . $flag, $values[$flag] ? 'true' : 'false');
            }
        }
        if (array_key_exists('nodes', $values)) {
            $this->settings->set(self::PREFIX . 'nodes', json_encode($values['nodes']));
        }
        $this->cache = null;
    }

    private function raw(string $key): mixed
    {
        if ($this->cache === null) {
            $this->cache = [];
            try {
                foreach (\Pterodactyl\Models\Setting::query()->where('key', 'like', self::PREFIX . '%')->get() as $row) {
                    $this->cache[substr($row->key, strlen(self::PREFIX))] = $row->value;
                }
            } catch (\Illuminate\Database\QueryException) {
            }
        }

        return $this->cache[$key] ?? null;
    }
}
