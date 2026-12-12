<?php

namespace Pterodactyl\Dacatz\Jobs;

use Pterodactyl\Jobs\Job;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Pterodactyl\Dacatz\Cord\CordException;
use Pterodactyl\Dacatz\Cord\CordInstaller;
use Pterodactyl\Dacatz\Models\CordServer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Turns Cord on or off for a server, or rewrites its config after a settings
 * change. Progress and errors are kept on the dacatz_cord_servers row.
 */
class CordJob extends Job implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public const ENABLE = 'enable';
    public const DISABLE = 'disable';
    public const CONFIG = 'config';

    public $timeout = 900;
    public $tries = 1;

    public function __construct(public int $serverId, public string $action)
    {
        $this->queue = 'standard';
    }

    public function handle(CordInstaller $installer): void
    {
        $server = Server::query()->find($this->serverId);
        $cord = CordServer::query()->where('server_id', $this->serverId)->first();
        if ($server === null || $cord === null) {
            return;
        }

        try {
            switch ($this->action) {
                case self::ENABLE:
                    if (!$cord->enabled) {
                        return;
                    }
                    $installer->install($server, $cord);
                    $cord->forceFill(['status' => CordServer::STATUS_ACTIVE, 'error' => null])->save();
                    break;
                case self::DISABLE:
                    if ($cord->enabled) {
                        return;
                    }
                    $installer->uninstall($server, $cord);
                    $cord->forceFill(['status' => CordServer::STATUS_OFF, 'error' => null])->save();
                    break;
                case self::CONFIG:
                    if (!$cord->enabled || $cord->status !== CordServer::STATUS_ACTIVE) {
                        return;
                    }
                    $installer->writeConfig($server, $cord);
                    break;
            }
        } catch (\Throwable $exception) {
            $message = $exception instanceof CordException
                ? $exception->getMessage()
                : 'Could not reach the server\'s node. Try again in a minute.';
            Log::warning('Cord job failed', ['server_id' => $server->id, 'action' => $this->action, 'error' => $exception->getMessage()]);
            $cord->forceFill(['status' => CordServer::STATUS_FAILED, 'error' => $message])->save();
        }
    }
}
