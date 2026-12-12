<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Remote;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Dacatz\Doorbell\Doorbell;
use Pterodactyl\Dacatz\Doorbell\DoorbellInstall;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Pterodactyl\Dacatz\Models\DoorbellNode;
use Pterodactyl\Http\Controllers\Controller;

/**
 * The node API the doorbell daemon calls: /api/remote/dacatz/doorbell/*.
 */
class DoorbellController extends Controller
{
    public function __construct(private Doorbell $doorbell)
    {
    }

    /** The daemon's poll: report in, get the sleeping servers to hold. */
    public function servers(Request $request): JsonResponse
    {
        $daemon = $this->daemon($request);
        $port = (int) $request->query('api_port');
        $daemon->forceFill([
            'last_seen_at' => now(),
            'last_ip' => $request->ip(),
            'ports_held' => max(0, min(65535, (int) $request->query('held'))),
            'api_port' => $port >= 1 && $port <= 65535 ? $port : $daemon->api_port,
            'api_scheme' => $request->query('scheme') === 'https' ? 'https' : 'http',
            'version' => mb_substr((string) $request->query('version', ''), 0, 64) ?: null,
        ])->save();

        return new JsonResponse([
            'servers' => $this->doorbell->servers($daemon->node),
            'release_key' => $daemon->release_key,
        ]);
    }

    /** A player tried to join a sleeping server. */
    public function wake(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|string|max:64',
            'player' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,16}$/'],
        ]);

        return new JsonResponse($this->doorbell->wake($this->daemon($request)->node, $data['uuid'], $data['player']));
    }

    /** The daemon binary, for the install command (built with `make build` in dacatz-doorbell/). */
    public function download(string $arch): BinaryFileResponse|JsonResponse
    {
        $path = DoorbellInstall::binaryPath($arch);
        if (!is_file($path)) {
            return new JsonResponse(['error' => 'Not built on the panel yet: run `make build` in dacatz-doorbell/.'], 404);
        }

        return response()->download($path, 'dacatz-doorbell', ['Content-Type' => 'application/octet-stream']);
    }

    private function daemon(Request $request): DoorbellNode
    {
        return $request->attributes->get('doorbell');
    }
}
