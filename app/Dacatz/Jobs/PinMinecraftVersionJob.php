<?php

namespace Pterodactyl\Dacatz\Jobs;

use Pterodactyl\Jobs\Job;
use Pterodactyl\Models\Server;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Pterodactyl\Dacatz\Minecraft\ServerVersion;

/**
 * After a server installs with MINECRAFT_VERSION=latest, write the real
 * version back so "latest" can't drift to a newer release later.
 */
class PinMinecraftVersionJob extends Job implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public $timeout = 120;
    public $tries = 1;

    public function __construct(public int $serverId)
    {
        $this->queue = 'standard';
    }

    public function handle(ServerVersion $version): void
    {
        $server = Server::query()->find($this->serverId);
        if ($server !== null) {
            $version->pin($server);
        }
    }
}
