<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\QuickBuild\DeletePlanServerRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\QuickBuild\UpdateQuickBuildRequest;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\SelfService\PlanService;
use Pterodactyl\Services\Servers\BuildModificationService;
use Pterodactyl\Services\Servers\ServerDeletionService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The pencil on the server list: resize (CPU/RAM/storage) and delete. Panel
 * admins are unrestricted; plan owners stay inside their plan.
 */
class QuickBuildController extends ClientApiController
{
    public function __construct(
        private BuildModificationService $builds,
        private PlanService $plans,
        private ServerDeletionService $deletion,
    ) {
        parent::__construct();
    }

    public function update(UpdateQuickBuildRequest $request, Server $server): JsonResponse
    {
        $user = $request->user();
        $before = ['memory' => $server->memory, 'cpu' => $server->cpu, 'disk' => $server->disk];
        $memory = (int) $request->input('memory');
        $cpu = (int) $request->input('cpu');
        $disk = (int) $request->input('disk', $server->disk);

        $server = PlanService::locked(function () use ($user, $server, $memory, $cpu, $disk) {
            $server->refresh();
            // Admins resize other people's servers freely, but their own
            // servers stay inside their own plan when they have one.
            $plan = app(\Pterodactyl\Dacatz\Plans\PlanLimiter::class)->planFor($user);
            if (!$user->root_admin || ($plan !== null && $server->owner_id === $user->id)) {
                if ($plan === null) {
                    throw new HttpException(403, 'Your account does not have a server plan.');
                }
                app(\Pterodactyl\Dacatz\Plans\PlanLimiter::class)->assertResize($plan, $user, $server, $memory, $cpu, $disk);
                $this->plans->assertNodeFits($server, $memory, $disk);
            }

            // Da Catz box guard: the node's machine must hold the new size.
            app(\Pterodactyl\Dacatz\BoxGuard\BoxGuard::class)->assertResize($server, $memory, $cpu);

            // BuildModificationService resets these limits when they're missing,
            // so pass the current values straight back.
            return $this->builds->handle($server, [
                'memory' => $memory,
                'cpu' => $cpu,
                'disk' => $disk,
                'database_limit' => $server->database_limit,
                'allocation_limit' => $server->allocation_limit,
                'backup_limit' => $server->backup_limit,
                // Plan servers keep their backup budget tied to their disk size.
                'backup_storage_limit' => $user->root_admin
                    ? $server->backup_storage_limit
                    : PlanService::backupLimitFor($disk),
            ]);
        });

        Activity::event('server:settings.quick-build')
            ->property(['old' => $before, 'new' => ['memory' => $memory, 'cpu' => $cpu, 'disk' => $disk]])
            ->log();

        return response()->json(['memory' => $server->memory, 'cpu' => $server->cpu, 'disk' => $server->disk]);
    }

    public function destroy(DeletePlanServerRequest $request, Server $server): JsonResponse
    {
        if (trim((string) $request->input('confirm_name')) !== $server->name) {
            throw new HttpException(422, 'Type the server name exactly to delete it.');
        }

        Activity::event('user:server.self-service-delete')
            ->property(['server' => $server->name, 'uuid' => $server->uuid])
            ->log();

        $this->deletion->handle($server);

        return response()->json([], 204);
    }
}
