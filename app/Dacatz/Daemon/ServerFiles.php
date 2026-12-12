<?php

namespace Pterodactyl\Dacatz\Daemon;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Modpacks\ModpackDaemon;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Repositories\Wings\DaemonFileRepository as WingsFiles;
use Pterodactyl\Repositories\Elytra\DaemonFileRepository as ElytraFiles;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository as ElytraPower;
use Pterodactyl\Repositories\Wings\DaemonServerRepository as WingsServer;
use Pterodactyl\Repositories\Elytra\DaemonServerRepository as ElytraServer;
use Pterodactyl\Repositories\Wings\DaemonCommandRepository as WingsCommand;
use Pterodactyl\Repositories\Elytra\DaemonCommandRepository as ElytraCommand;

/**
 * The modpack installer's daemon helper plus the few extra file and power
 * calls Da Catz additions need (read/write a file, restart). Routed to Wings
 * or Elytra by the node's daemon type, so it works on either.
 */
class ServerFiles extends ModpackDaemon
{
    /** File names in a directory (empty when it doesn't exist). */
    public function names(Server $server, string $directory): array
    {
        try {
            return array_values(array_filter(array_map(
                fn ($entry) => is_array($entry) ? ($entry['name'] ?? null) : null,
                $this->list($server, $directory),
            ), 'is_string'));
        } catch (DaemonConnectionException) {
            return [];
        }
    }

    public function read(Server $server, string $path, int $limit = 4 * 1024 * 1024): ?string
    {
        try {
            return $this->repository($server)->getContent($path, $limit);
        } catch (DaemonConnectionException) {
            return null;
        }
    }

    public function write(Server $server, string $path, string $content): void
    {
        $directory = trim(dirname('/' . ltrim($path, '/')), '/');
        if ($directory !== '') {
            $this->mkdirs($server, $directory);
        }
        $this->repository($server)->putContent($path, $content);
    }

    /** Create every missing directory of a relative path ("config/foo"). */
    public function mkdirs(Server $server, string $path): void
    {
        $current = '';
        foreach (array_filter(explode('/', trim($path, '/')), fn ($part) => $part !== '') as $part) {
            $current = $current === '' ? $part : $current . '/' . $part;
            $this->mkdir($server, $current);
        }
    }

    /**
     * Send a power signal through the panel's (guarded) power repository.
     * Offline servers rejecting a signal are not an error here.
     */
    public function power(Server $server, string $signal): void
    {
        $repository = $this->isWings($server) ? app(WingsPower::class) : app(ElytraPower::class);
        try {
            $repository->setServer($server)->send($signal);
        } catch (DaemonConnectionException) {
        }
    }

    /** Run console commands on a running server. */
    public function command(Server $server, array $commands): void
    {
        $repository = $this->isWings($server) ? app(WingsCommand::class) : app(ElytraCommand::class);
        $repository->setServer($server)->send($commands);
    }

    /** Push the panel's copy of the server config (startup, limits) to the daemon. */
    public function sync(Server $server): void
    {
        $repository = $this->isWings($server) ? app(WingsServer::class) : app(ElytraServer::class);
        try {
            $repository->setServer($server)->sync();
        } catch (DaemonConnectionException) {
            // The daemon fetches the config again on the next start anyway.
        }
    }

    /**
     * Newest modification time (unix) of the files in a directory whose names
     * match a pattern, or null when there are none.
     */
    public function newest(Server $server, string $directory, string $pattern): ?int
    {
        try {
            $entries = $this->list($server, $directory);
        } catch (DaemonConnectionException) {
            return null;
        }
        $newest = null;
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || !preg_match($pattern, $entry['name'])) {
                continue;
            }
            $time = isset($entry['modified']) ? strtotime((string) $entry['modified']) : false;
            if ($time !== false && ($newest === null || $time > $newest)) {
                $newest = $time;
            }
        }

        return $newest;
    }

    private function repository(Server $server): WingsFiles|ElytraFiles
    {
        $repository = $this->isWings($server) ? app(WingsFiles::class) : app(ElytraFiles::class);

        return $repository->setServer($server);
    }

    private function isWings(Server $server): bool
    {
        return strtolower((string) $server->node->daemonType) === 'wings';
    }
}
