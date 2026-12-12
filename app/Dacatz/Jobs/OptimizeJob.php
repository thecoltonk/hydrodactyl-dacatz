<?php

namespace Pterodactyl\Dacatz\Jobs;

use Pterodactyl\Jobs\Job;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;

/** Runs auto-optimize on one server (queued by the minute scheduler). */
class OptimizeJob extends Job implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public $timeout = 1800;
    public $tries = 1;

    public function __construct(public int $serverId)
    {
        $this->queue = 'standard';
    }

    public function handle(AutoOptimizer $optimizer): void
    {
        $row = OptimizeServer::query()->where('server_id', $this->serverId)->first();
        $server = Server::query()->find($this->serverId);
        if ($row === null || $server === null || $row->status !== OptimizeServer::STATUS_RUNNING) {
            return;
        }

        try {
            $optimizer->optimize($server, $row);
        } catch (\Throwable $exception) {
            Log::warning('Auto-optimize failed', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
            $row->forceFill([
                'status' => OptimizeServer::STATUS_FAILED,
                'notice' => 'Auto-optimize could not finish: ' . mb_substr($exception->getMessage(), 0, 300),
            ])->save();
        }
    }
}
