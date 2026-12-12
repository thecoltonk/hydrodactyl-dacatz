<?php

namespace Pterodactyl\Dacatz\Doorbell;

use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Dacatz\Power\GuardsStarts;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Models\DoorbellNode;

/**
 * Start check, registered last: before any start of a server the doorbell
 * may be holding, ask the node's daemon to free the port and wait for it.
 * If the daemon can't be reached, log it and start anyway.
 *
 * guards() makes the console use the panel's power endpoint for these
 * servers (the websocket token leaves out control.start), so console starts
 * come through here too.
 */
class DoorbellRelease implements GuardsStarts
{
    public const TIMEOUT_SECONDS = 4;

    private ?string $skip = null;

    /** Don't call the daemon for this server (it already freed the port). Null clears. */
    public function skip(?Server $server): void
    {
        $this->skip = $server?->uuid;
    }

    public function guards(Server $server): bool
    {
        return $this->mayHold($server) !== null;
    }

    public function __invoke(Server $server): void
    {
        if ($this->skip === $server->uuid) {
            return;
        }
        $daemon = $this->mayHold($server);
        if ($daemon === null) {
            return;
        }
        $this->release($daemon, $server);
    }

    /**
     * The node's daemon, when it may be holding this server's port: the panel
     * listed the server to it recently (whatever has changed since).
     */
    public function mayHold(Server $server): ?DoorbellNode
    {
        try {
            $listed = SleepServer::query()->where('server_id', $server->id)
                ->where('doorbell_listed_at', '>', now()->subSeconds(Doorbell::HOLD_SECONDS))
                ->exists();
            if (!$listed) {
                return null;
            }

            return DoorbellNode::query()->with('node')->where('node_id', $server->node_id)->first();
        } catch (\Illuminate\Database\QueryException) {
            return null; // before migrations
        }
    }

    public function release(DoorbellNode $daemon, Server $server): bool
    {
        $node = $daemon->node;
        if ($node === null || !$daemon->api_port) {
            Log::warning('Doorbell release skipped: daemon has not reported its API port', ['server' => $server->uuid, 'node_id' => $daemon->node_id]);

            return false;
        }
        $url = sprintf('%s://%s:%d/release', $daemon->api_scheme === 'https' ? 'https' : 'http', $node->getInternalFqdn(), $daemon->api_port);
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(2)
                ->withToken($daemon->release_key)
                ->acceptJson()
                ->post($url, ['uuid' => $server->uuid]);
            if ($response->successful()) {
                SleepServer::query()->where('server_id', $server->id)->update(['doorbell_listed_at' => null]);

                return true;
            }
            Log::warning('Doorbell release refused; starting anyway', ['server' => $server->uuid, 'status' => $response->status()]);
        } catch (\Throwable $exception) {
            Log::warning('Doorbell unreachable; starting anyway', ['server' => $server->uuid, 'error' => $exception->getMessage()]);
        }

        return false;
    }
}
