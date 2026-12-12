<?php

namespace Pterodactyl\Dacatz\Sleep;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Services\MinecraftPlayers\ServerQuery;
use Pterodactyl\Services\MinecraftPlayers\PlayerTarget;

/**
 * Players online right now, using the Players feature's query client (UDP
 * Query when enabled, else the server list ping). Null when it can't tell.
 */
class PlayerCounter
{
    public function __construct(private ServerFiles $files, private PlayerTarget $targets, private ServerQuery $query)
    {
    }

    public function supports(Server $server): bool
    {
        return $this->targets->supports($server);
    }

    public function online(Server $server): ?int
    {
        if (!$this->targets->supports($server)) {
            return null;
        }
        $target = $this->targets->resolve($server, $this->files->read($server, 'server.properties', 65536));
        if ($target === null) {
            return null;
        }
        $result = $this->query->players($target);

        return ($result['status'] ?? null) === 'available' && is_int($result['online'] ?? null) ? $result['online'] : null;
    }
}
