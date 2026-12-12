<?php

namespace Pterodactyl\Dacatz\BoxGuard;

/**
 * Host CPU, steal time and RAM from /proc. Only meaningful when the panel runs
 * on the node's machine: a container still sees the host's /proc/stat and
 * /proc/meminfo unless something like LXCFS is mounted over them.
 */
class HostStats
{
    public function __construct(private string $procRoot = '/proc')
    {
    }

    /**
     * Raw counters; rates need two samples (see rates()).
     *
     * @return array{cpu: int[], mem_total_kb: int, mem_available_kb: int}|null
     */
    public function sample(): ?array
    {
        $stat = @file_get_contents($this->procRoot . '/stat');
        $meminfo = @file_get_contents($this->procRoot . '/meminfo');
        if (!is_string($stat) || !is_string($meminfo)) {
            return null;
        }
        if (!preg_match('/^cpu\s+([\d\s]+)$/m', $stat, $match)) {
            return null;
        }
        // user nice system idle iowait irq softirq steal
        $cpu = array_map('intval', array_slice(preg_split('/\s+/', trim($match[1])) ?: [], 0, 8));
        $cpu = array_pad($cpu, 8, 0);

        $mem = [];
        foreach (['MemTotal', 'MemAvailable'] as $key) {
            $mem[$key] = preg_match('/^' . $key . ':\s+(\d+)/m', $meminfo, $m) ? (int) $m[1] : 0;
        }
        if ($mem['MemTotal'] <= 0) {
            return null;
        }

        return ['cpu' => $cpu, 'mem_total_kb' => $mem['MemTotal'], 'mem_available_kb' => $mem['MemAvailable']];
    }

    /**
     * @param array{cpu: int[]} $previous
     * @param array{cpu: int[], mem_total_kb: int, mem_available_kb: int} $current
     *
     * @return array{cpu_percent: float, steal_percent: float, ram_percent: float}
     */
    public static function rates(array $previous, array $current): array
    {
        $delta = array_map(fn ($a, $b) => max(0, $b - $a), $previous['cpu'], $current['cpu']);
        $total = array_sum($delta);
        $idle = $delta[3] + $delta[4];
        $steal = $delta[7];

        return [
            'cpu_percent' => $total > 0 ? round(100 * ($total - $idle) / $total, 1) : 0.0,
            'steal_percent' => $total > 0 ? round(100 * $steal / $total, 1) : 0.0,
            'ram_percent' => round(100 * ($current['mem_total_kb'] - $current['mem_available_kb']) / $current['mem_total_kb'], 1),
        ];
    }
}
