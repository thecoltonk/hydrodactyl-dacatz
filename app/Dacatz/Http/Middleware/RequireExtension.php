<?php

namespace Pterodactyl\Dacatz\Http\Middleware;

use Illuminate\Http\Request;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 404s a route when its Da Catz feature is off for the requester.
 *
 * Usage: ->middleware('extension:players'). On server routes the server owner's
 * plan decides; elsewhere the signed-in user's. Append ",admin" to let root
 * admins through even when the feature is switched off (admin resize).
 */
class RequireExtension
{
    public function __construct(private ExtensionManager $extensions)
    {
    }

    public function handle(Request $request, \Closure $next, string $key, ?string $adminBypass = null): mixed
    {
        $user = $request->user();
        if ($adminBypass === 'admin' && $user?->root_admin) {
            return $next($request);
        }

        $server = $request->route('server');
        $allowed = $server instanceof Server
            ? $this->extensions->allowsForServer($key, $server, $user)
            : $this->extensions->allows($key, $user, $user);

        if (!$allowed) {
            throw new NotFoundHttpException();
        }

        return $next($request);
    }
}
