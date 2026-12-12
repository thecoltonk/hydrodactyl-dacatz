<?php

namespace Pterodactyl\Dacatz\Power;

use Pterodactyl\Models\Server;

/**
 * A start check that can say up front whether it cares about a server.
 */
interface GuardsStarts
{
    public function guards(Server $server): bool;

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
     */
    public function __invoke(Server $server): void;
}
