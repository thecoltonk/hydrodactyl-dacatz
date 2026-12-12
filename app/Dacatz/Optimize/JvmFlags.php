<?php

namespace Pterodactyl\Dacatz\Optimize;

/**
 * Aikar-style G1 flags with the heap a bit under the container's memory limit
 * (the JVM also needs room for metaspace, threads and native buffers).
 */
class JvmFlags
{
    /** Below this, there's no room to size a heap sensibly; leave the egg's flags alone. */
    public const MIN_MEMORY_MB = 1024;

    public static function heapFor(int $memoryMb): ?int
    {
        if ($memoryMb < self::MIN_MEMORY_MB) {
            return null;
        }
        $overhead = (int) max(384, min(1536, round($memoryMb * 0.15)));

        return max(512, $memoryMb - $overhead);
    }

    public static function flags(int $heapMb): string
    {
        $big = $heapMb >= 12 * 1024;

        return implode(' ', [
            "-Xms{$heapMb}M",
            "-Xmx{$heapMb}M",
            '-XX:+UseG1GC',
            '-XX:+ParallelRefProcEnabled',
            '-XX:MaxGCPauseMillis=200',
            '-XX:+UnlockExperimentalVMOptions',
            '-XX:+DisableExplicitGC',
            '-XX:+AlwaysPreTouch',
            '-XX:G1NewSizePercent=' . ($big ? 40 : 30),
            '-XX:G1MaxNewSizePercent=' . ($big ? 50 : 40),
            '-XX:G1HeapRegionSize=' . ($big ? '16M' : '8M'),
            '-XX:G1ReservePercent=' . ($big ? 15 : 20),
            '-XX:G1HeapWastePercent=5',
            '-XX:G1MixedGCCountTarget=4',
            '-XX:InitiatingHeapOccupancyPercent=' . ($big ? 20 : 15),
            '-XX:G1MixedGCLiveThresholdPercent=90',
            '-XX:G1RSetUpdatingPauseTimePercent=5',
            '-XX:SurvivorRatio=32',
            '-XX:+PerfDisableSharedMem',
            '-XX:MaxTenuringThreshold=1',
            '-Dusing.aikars.flags=https://mcflags.emc.gs',
            '-Daikars.new.flags=true',
        ]);
    }

    /**
     * Rewrite a startup command that runs java: drop its heap/GC flags and put
     * the tuned ones right after "java". Returns null for anything else.
     */
    public static function apply(string $startup, int $memoryMb): ?string
    {
        $heap = self::heapFor($memoryMb);
        if ($heap === null || !preg_match('/\A(\s*)(java)(\s)/', $startup, $m)) {
            return null;
        }
        $rest = substr($startup, strlen($m[0]));
        $rest = (string) preg_replace('/(?<=^|\s)(?:-Xm[sxn]\S+|-XX:\S+|-Dusing\.aikars\.flags=\S*|-Daikars\.new\.flags=\S*)(?=\s|$)/', '', $rest);
        $rest = trim((string) preg_replace('/[ \t]{2,}/', ' ', $rest));

        return $m[1] . 'java ' . self::flags($heap) . ($rest === '' ? '' : ' ' . $rest);
    }
}
