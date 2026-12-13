<?php

namespace Pterodactyl\Dacatz\Optimize;

use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\ServerOperation;
use Pterodactyl\Dacatz\Jobs\OptimizeJob;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Minecraft\ServerTarget;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Auto-optimize: after a server is created or a modpack is installed, add
 * curated performance mods (or tune Paper/Spigot), size the JVM heap to the
 * container, scale simulation-distance to the CPU limit and queue a Chunky
 * pregen. Then watch the first boot and undo the mods if it crashes.
 */
class AutoOptimizer
{
    /** How long a first boot may sit in "starting" before it counts as failed. */
    public const BOOT_TIMEOUT_MINUTES = 15;

    /** Uptime in "running" that counts as a good boot. */
    public const BOOT_OK_MS = 60_000;

    public function __construct(
        private OptimizeSettings $settings,
        private ModPicker $picker,
        private ConfigTuner $tuner,
        private ServerFiles $files,
        private ServerTarget $target,
        private ServerStates $states,
        private ExtensionManager $extensions,
    ) {
    }

    public function allowed(Server $server): bool
    {
        return $this->extensions->allowsForServer(Feature::AUTO_OPTIMIZE, $server);
    }

    public function rowFor(Server $server): OptimizeServer
    {
        return OptimizeServer::query()->firstOrNew(['server_id' => $server->id], ['enabled' => $this->settings->defaultOn()]);
    }

    // ---- Hooks ------------------------------------------------------------

    public function serverCreated(Server $server): void
    {
        if (!$this->allowed($server) || !$this->settings->defaultOn()) {
            return;
        }
        OptimizeServer::query()->firstOrCreate(['server_id' => $server->id], [
            'enabled' => true,
            'status' => OptimizeServer::STATUS_PENDING,
            'trigger' => 'created',
        ]);
    }

    /** A modpack install wiped the server's files: start over. */
    public function afterModpackInstall(Server $server): void
    {
        if (!$this->allowed($server)) {
            return;
        }
        $row = $this->rowFor($server);
        if (!$row->enabled) {
            return;
        }
        $row->forceFill([
            'status' => OptimizeServer::STATUS_PENDING,
            'trigger' => 'modpack',
            'added' => null,
            'skipped' => null,
            'changes' => null,
            'original_startup' => null,
            'notice' => null,
            'boot_started_at' => null,
            'boot_checks' => 0,
        ])->save();
    }

    /**
     * A start through the panel begins the first boot right away: a server that
     * crashes within seconds would otherwise be offline again before the next
     * scheduler tick and never be noticed (found by tests/e2e). A stop/kill
     * during the first boot isn't a crash.
     */
    public function signalSent(Server $server, string $signal): void
    {
        $signal = strtolower(trim($signal));
        $rows = OptimizeServer::query()->where('server_id', $server->id)
            ->where('status', OptimizeServer::STATUS_AWAITING_BOOT);
        if ($signal === 'start' || $signal === 'restart') {
            $rows->whereNull('boot_started_at')->update(['boot_started_at' => now(), 'boot_checks' => 0]);

            return;
        }
        if ($signal === 'stop' || $signal === 'kill') {
            $rows->update(['boot_started_at' => null, 'boot_checks' => 0]);
        }
    }

    // ---- Scheduler --------------------------------------------------------

    public function tick(): void
    {
        $rows = OptimizeServer::query()->with('server.node')
            ->where('enabled', true)
            ->whereIn('status', [OptimizeServer::STATUS_PENDING, OptimizeServer::STATUS_AWAITING_BOOT])
            ->get();
        foreach ($rows as $row) {
            $server = $row->server;
            if ($server === null) {
                continue;
            }
            try {
                if ($row->status === OptimizeServer::STATUS_PENDING) {
                    if ($this->allowed($server) && $this->ready($server)) {
                        $row->forceFill(['status' => OptimizeServer::STATUS_RUNNING])->save();
                        OptimizeJob::dispatch($server->id);
                    }
                } else {
                    $this->watch($server, $row);
                }
            } catch (\Throwable $exception) {
                Log::warning('Auto-optimize tick failed', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /** Installed, not suspended, and nothing else (modpack install, egg change...) working on it. */
    public function ready(Server $server): bool
    {
        return $server->isInstalled() && !$server->isSuspended()
            && !ServerOperation::query()->where('server_id', $server->id)
                ->whereIn('status', [ServerOperation::STATUS_PENDING, ServerOperation::STATUS_RUNNING])
                ->exists();
    }

    // ---- Optimizing -------------------------------------------------------

    public function optimize(Server $server, OptimizeServer $row): void
    {
        $target = $this->target->detect($server);
        if ($target['kind'] === null || $target['minecraft'] === null) {
            $row->forceFill([
                'status' => OptimizeServer::STATUS_SKIPPED,
                'notice' => $target['kind'] === null
                    ? 'Not a modded or Paper/Spigot Minecraft server, so there was nothing to optimize.'
                    : 'Could not tell which Minecraft version this server runs. Start it once, then run auto-optimize again.',
            ])->save();

            return;
        }

        // Keep tracking mods added by an earlier run that are still there.
        $added = [];
        foreach ((array) $row->added as $entry) {
            if (is_array($entry) && in_array($entry['file'] ?? null, $this->files->names($server, $entry['dir'] ?? 'mods'), true)) {
                $added[] = $entry;
            }
        }
        $skipped = [];
        $changes = [];
        $pregen = $this->settings->pregenRadius();
        $hasChunky = false;

        if ($target['kind'] === 'mod') {
            $this->files->mkdirs($server, 'mods');
            $installed = $this->files->names($server, 'mods');
            $result = $this->picker->pick($this->settings->modsFor($target['loader']), $target['loader'], $target['minecraft'], $installed);
            foreach ($result['add'] as $mod) {
                $this->files->pull($server, $mod['url'], '/mods', $mod['filename']);
                $added[] = ['file' => $mod['filename'], 'dir' => 'mods', 'slug' => $mod['slug'], 'title' => $mod['title'], 'version_id' => $mod['version_id']];
            }
            $skipped = $result['skipped'];
            $hasChunky = $this->picker->present(['chunky'], array_merge($installed, array_column($added, 'file')));
        } else {
            if ($this->settings->paperTuning()) {
                $tuned = $this->tuner->paper($server);
                $changes['paper'] = $tuned === [] ? 'after_first_boot' : $tuned;
                if (count($tuned) < 2) {
                    // spigot.yml / paper-world-defaults.yml appear on the first start.
                    $changes['paper_pending'] = true;
                }
            }
            $plugins = $this->files->names($server, 'plugins');
            $hasChunky = $this->picker->present(['chunky'], $plugins);
            if ($pregen > 0 && !$hasChunky) {
                $build = $this->picker->build('chunky', ['paper', 'spigot', 'bukkit'], $target['minecraft']);
                if ($build !== null) {
                    $this->files->mkdirs($server, 'plugins');
                    $this->files->pull($server, $build['url'], '/plugins', $build['filename']);
                    $added[] = ['file' => $build['filename'], 'dir' => 'plugins', 'slug' => 'chunky', 'title' => 'Chunky', 'version_id' => $build['version_id']];
                    $hasChunky = true;
                } else {
                    $skipped[] = ['slug' => 'chunky', 'title' => 'Chunky', 'reason' => sprintf('no build for %s %s', ucfirst((string) $target['loader']), $target['minecraft'])];
                }
            }
        }

        $original = $row->original_startup;
        if ($this->settings->jvmFlags()) {
            $tuned = JvmFlags::apply((string) $server->startup, (int) $server->memory);
            if ($tuned !== null && $tuned !== $server->startup) {
                $original ??= (string) $server->startup;
                $server->forceFill(['startup' => $tuned])->save();
                $this->files->sync($server);
            }
            if ($tuned !== null) {
                $changes['jvm_heap_mb'] = JvmFlags::heapFor((int) $server->memory);
            }
        }

        if ($this->settings->simulationDistance()) {
            $distance = $this->tuner->simulationDistance($server);
            if ($distance !== null) {
                $changes['simulation_distance'] = $distance;
            }
        }

        if ($pregen > 0 && $hasChunky) {
            $changes['pregen'] = ['radius' => $pregen, 'state' => 'queued'];
        }

        $row->forceFill([
            'status' => OptimizeServer::STATUS_AWAITING_BOOT,
            'loader' => $target['loader'],
            'minecraft' => $target['minecraft'],
            'added' => $added,
            'skipped' => $skipped,
            'changes' => $changes,
            'original_startup' => $original,
            'notice' => null,
            'notice_dismissed' => false,
            'optimized_at' => now(),
            'boot_started_at' => null,
            'boot_checks' => 0,
        ])->save();

        // Running already (e.g. a manual re-run): restart so the first boot happens now.
        if ($this->states->isActive($server)) {
            try {
                $this->files->power($server, 'restart');
            } catch (\Throwable $exception) {
                Log::info('Auto-optimize could not restart the server', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    // ---- First boot -------------------------------------------------------

    public function watch(Server $server, OptimizeServer $row): void
    {
        $node = $server->node;
        $entry = $node === null ? null : ($this->states->forNode($node, true)[$server->uuid] ?? null);
        if ($entry === null) {
            return; // daemon unreachable: try again next minute
        }
        $state = $entry['state'];

        if ($row->boot_started_at === null) {
            if (!in_array($state, ['starting', 'running'], true)) {
                return; // hasn't been started since optimizing
            }
            $row->forceFill(['boot_started_at' => now(), 'boot_checks' => 0])->save();
        }

        if ($state === 'running') {
            if ($entry['uptime'] >= self::BOOT_OK_MS || $row->boot_checks >= 1) {
                $this->bootSucceeded($server, $row);
            } else {
                $row->forceFill(['boot_checks' => $row->boot_checks + 1])->save();
            }

            return;
        }
        if ($state === 'starting' || $state === 'stopping') {
            if ($row->boot_started_at->lt(now()->subMinutes(self::BOOT_TIMEOUT_MINUTES))) {
                $this->files->power($server, 'kill');
                $this->rollback($server, $row, sprintf('did not finish starting within %d minutes', self::BOOT_TIMEOUT_MINUTES));
            }

            return;
        }

        // Offline before it ever finished starting: crash, or a normal stop?
        $log = (string) $this->files->read($server, 'logs/latest.log', 2 * 1024 * 1024);
        if (stripos($log, 'agree to the EULA') !== false) {
            // First start stops itself until the EULA is accepted; wait for the next one.
            $row->forceFill(['boot_started_at' => null, 'boot_checks' => 0])->save();

            return;
        }
        $report = $this->files->newest($server, 'crash-reports', '/\Acrash-.+\.txt\z/');
        $crashed = ($report !== null && $report >= $row->boot_started_at->getTimestamp() - 60)
            || !str_contains($log, 'Stopping server');
        if ($crashed) {
            $this->rollback($server, $row, 'crashed');
        } else {
            $row->forceFill(['boot_started_at' => null, 'boot_checks' => 0])->save();
        }
    }

    public function bootSucceeded(Server $server, OptimizeServer $row): void
    {
        $changes = (array) $row->changes;
        if (($changes['pregen']['state'] ?? null) === 'queued') {
            try {
                $this->files->command($server, ['chunky radius ' . (int) $changes['pregen']['radius'], 'chunky start']);
                $changes['pregen']['state'] = 'started';
            } catch (\Throwable $exception) {
                $changes['pregen']['state'] = 'failed';
                Log::info('Auto-optimize could not start Chunky', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
            }
        }
        if (!empty($changes['paper_pending'])) {
            $tuned = $this->tuner->paper($server);
            $changes['paper'] = $tuned === [] ? 'not_found' : $tuned;
            unset($changes['paper_pending']);
        }
        $row->forceFill(['status' => OptimizeServer::STATUS_DONE, 'changes' => $changes])->save();
    }

    public function rollback(Server $server, OptimizeServer $row, string $why): void
    {
        $titles = $this->removeAdded($server, $row);
        $restored = $this->restoreStartup($server, $row);

        $notice = sprintf('The first start after auto-optimize %s', $why);
        if ($titles !== []) {
            $notice .= sprintf(', so the panel removed the %d mod(s) it added (%s)', count($titles), implode(', ', $titles));
        }
        if ($restored) {
            $notice .= ($titles === [] ? ', so the panel put' : ' and put') . ' the original startup flags back';
        }
        $notice .= '. Start the server again; auto-optimize won\'t retry until you ask it to.';

        $row->forceFill([
            'status' => OptimizeServer::STATUS_ROLLED_BACK,
            'added' => [],
            'original_startup' => null,
            'notice' => $notice,
            'notice_dismissed' => false,
        ])->save();
        Log::notice('Auto-optimize rolled back a server', ['server_id' => $server->id, 'reason' => $why]);
    }

    /** Owner asked to take the added mods and JVM flags back out. */
    public function undo(Server $server, OptimizeServer $row): void
    {
        $this->removeAdded($server, $row);
        $this->restoreStartup($server, $row);
        $row->forceFill(['status' => OptimizeServer::STATUS_UNDONE, 'added' => [], 'original_startup' => null, 'notice' => null])->save();
    }

    /** @return string[] titles of what was removed */
    private function removeAdded(Server $server, OptimizeServer $row): array
    {
        $byDir = [];
        $titles = [];
        foreach ((array) $row->added as $entry) {
            if (is_array($entry) && is_string($entry['file'] ?? null)) {
                $byDir[$entry['dir'] ?? 'mods'][] = $entry['file'];
                $titles[] = (string) ($entry['title'] ?? $entry['file']);
            }
        }
        foreach ($byDir as $dir => $names) {
            $present = array_values(array_intersect($names, $this->files->names($server, $dir)));
            $this->files->delete($server, '/' . $dir, $present);
        }

        return $titles;
    }

    private function restoreStartup(Server $server, OptimizeServer $row): bool
    {
        if ($row->original_startup === null || $row->original_startup === '') {
            return false;
        }
        $server->forceFill(['startup' => $row->original_startup])->save();
        $this->files->sync($server);

        return true;
    }
}
