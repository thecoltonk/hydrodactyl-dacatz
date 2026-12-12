<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Client;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\BoxGuard\BoxGuard;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class BoxController extends ClientApiController
{
    public function __construct(private BoxGuard $guard)
    {
        parent::__construct();
    }

    /** Free RAM/CPU on this server's machine, not counting the server itself. */
    public function server(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        if (!$user->root_admin && $user->id !== $server->owner_id) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['box' => $this->guard->freeFor($server)]);
    }
}
