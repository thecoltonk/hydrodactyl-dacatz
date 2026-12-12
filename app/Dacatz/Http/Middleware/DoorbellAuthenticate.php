<?php

namespace Pterodactyl\Dacatz\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Dacatz\Models\DoorbellNode;

/**
 * Bearer token of a node's doorbell daemon (generated on Admin → Auto-sleep →
 * Wake on join, stored hashed). Puts the DoorbellNode on the request.
 */
class DoorbellAuthenticate
{
    public function handle(Request $request, Closure $next): mixed
    {
        $token = (string) $request->bearerToken();
        $daemon = $token === '' ? null : DoorbellNode::findByToken($token);
        if ($daemon === null || $daemon->node === null) {
            return new JsonResponse(['error' => 'Unknown doorbell token.'], 401);
        }
        $request->attributes->set('doorbell', $daemon);

        return $next($request);
    }
}
