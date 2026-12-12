<?php

namespace Pterodactyl\Dacatz;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;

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
}
