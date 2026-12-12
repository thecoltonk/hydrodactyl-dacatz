<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Client;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Optimize\AutoOptimizer;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Auto-optimize on the server's Settings page (and its rollback notice on the
 * console). Owners and admins only.
 */
class OptimizeController extends ClientApiController
{
    public function __construct(private AutoOptimizer $optimizer)
    {
        parent::__construct();
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);

        return new JsonResponse($this->payload($this->optimizer->rowFor($server)));
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $data = $request->validate(['enabled' => 'required|boolean']);

        $row = $this->optimizer->rowFor($server);
        $row->enabled = (bool) $data['enabled'];
        if (!$row->exists) {
            // Never optimized: switching it on queues a first run.
            $row->forceFill(['status' => $row->enabled ? OptimizeServer::STATUS_PENDING : OptimizeServer::STATUS_UNDONE, 'trigger' => 'manual']);
        }
        $row->save();
        Activity::event($row->enabled ? 'server:optimize.enabled' : 'server:optimize.disabled')->log();

        return new JsonResponse($this->payload($row));
    }

    public function run(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $row = $this->optimizer->rowFor($server);
        if ($row->busy()) {
            throw new HttpException(409, 'Auto-optimize is already running on this server.');
        }
        $row->forceFill([
            'enabled' => true,
            'status' => OptimizeServer::STATUS_PENDING,
            'trigger' => 'manual',
            'notice' => null,
        ])->save();
        Activity::event('server:optimize.run')->log();

        return new JsonResponse($this->payload($row));
    }

    public function undo(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $row = $this->optimizer->rowFor($server);
        if (!$row->exists || $row->busy()) {
            throw new HttpException(409, 'There is nothing to undo right now.');
        }
        $this->optimizer->undo($server, $row);
        Activity::event('server:optimize.undo')->log();

        return new JsonResponse($this->payload($row->refresh()));
    }

    public function dismiss(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $row = $this->optimizer->rowFor($server);
        if ($row->exists) {
            $row->forceFill(['notice_dismissed' => true])->save();
        }

        return new JsonResponse($this->payload($row));
    }

    private function payload(OptimizeServer $row): array
    {
        return [
            'enabled' => (bool) $row->enabled,
            'status' => $row->exists ? $row->status : null,
            'trigger' => $row->trigger,
            'loader' => $row->loader,
            'minecraft' => $row->minecraft,
            'added' => array_values(array_map(fn ($entry) => [
                'title' => (string) ($entry['title'] ?? $entry['file'] ?? ''),
                'file' => (string) ($entry['file'] ?? ''),
            ], array_filter((array) $row->added, 'is_array'))),
            'skipped' => array_values(array_filter((array) $row->skipped, 'is_array')),
            'changes' => (object) ((array) $row->changes),
            'jvm_tuned' => $row->original_startup !== null,
            'notice' => $row->notice,
            'notice_dismissed' => (bool) $row->notice_dismissed,
            'optimized_at' => $row->optimized_at?->toAtomString(),
        ];
    }

    private function authorizeOwner(Request $request, Server $server): void
    {
        $user = $request->user();
        if (!$user->root_admin && $user->id !== $server->owner_id) {
            throw new NotFoundHttpException();
        }
    }
}
