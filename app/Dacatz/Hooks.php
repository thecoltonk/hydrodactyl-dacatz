<?php

namespace Pterodactyl\Dacatz;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;
use Pterodactyl\Dacatz\Jobs\PinMinecraftVersionJob;
use Pterodactyl\Dacatz\Minecraft\VersionDetector;

/**
 * Single entry points called from upstream/fork code, so each hook point is
 * one line there. Never throws: a Da Catz addition must not break the caller.
 */
class Hooks
{
    /** A modpack was installed: its wipe removed anything Da Catz added. */
    public static function modpackInstalled(Server $server): void
    {
        try {
            app(VersionDetector::class)->forget($server);
            app(AutoOptimizer::class)->afterModpackInstall($server);

            $cord = CordServer::query()->where('server_id', $server->id)->where('enabled', true)->first();
            if ($cord !== null) {
                $cord->forceFill(['status' => CordServer::STATUS_INSTALLING, 'jar' => null, 'error' => null])->save();
                CordJob::dispatch($server->id, CordJob::ENABLE);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** The daemon finished (re)installing a server: forget its version and pin "latest". */
    public static function installFinished(Server $server, bool $successful): void
    {
        try {
            app(VersionDetector::class)->forget($server);
            if ($successful) {
                PinMinecraftVersionJob::dispatch($server->id);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
