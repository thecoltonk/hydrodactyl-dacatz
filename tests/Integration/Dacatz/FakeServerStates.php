<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Daemon\ServerStates;

/**
 * Server states without a daemon: tests say which servers are running.
 */
class FakeServerStates extends ServerStates
{
    /** @var array<int, string> server id => state */
    public array $states = [];

    /** @var array<int, array<string, array<string, mixed>>> node id => uuid => entry */
    public array $nodes = [];

    public function forNode(Node $node, bool $fresh = false): ?array
    {
        return $this->nodes[$node->id] ?? [];
    }

    public function state(Server $server): ?string
    {
        return $this->states[$server->id] ?? 'offline';
    }

    public function running(Server ...$servers): self
    {
        foreach ($servers as $server) {
            $this->states[$server->id] = 'running';
        }

        return $this;
    }

    public function markStarted(Server $server): void
    {
        $this->states[$server->id] = 'starting';
    }

    public function forgetStarted(Server $server): void
    {
    }
}
