<?php

namespace Pterodactyl\Dacatz\Daemon;

use GuzzleHttp\Exception\TransferException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Repositories\Wings\DaemonRepository;

/**
 * Node-wide reads from the daemon (Wings, and Elytra which shares the API).
 */
class DaemonStatsRepository extends DaemonRepository
{
    /**
     * Every server on the node with its state and live usage.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws DaemonConnectionException
     */
    public function servers(): array
    {
        try {
            $response = $this->getHttpClient()->get('/api/servers');
        } catch (TransferException $exception) {
            throw new DaemonConnectionException($exception, false);
        }

        $data = json_decode($response->getBody()->__toString(), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Host details (CPU threads, total memory) from /api/system?v=2.
     *
     * @return array<string, mixed>
     *
     * @throws DaemonConnectionException
     */
    public function system(): array
    {
        try {
            $response = $this->getHttpClient()->get('/api/system?v=2');
        } catch (TransferException $exception) {
            throw new DaemonConnectionException($exception, false);
        }

        $data = json_decode($response->getBody()->__toString(), true);

        return is_array($data) ? $data : [];
    }
}
