<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Client;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Sleep\SleepPolicy;
use Pterodactyl\Dacatz\Doorbell\Doorbell;
use Pterodactyl\Dacatz\Sleep\PlayerCounter;
use Pterodactyl\Dacatz\Sleep\SleepSettings;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Auto-sleep on the server's Settings page (follow the plan, always, never,
 * and after how long), plus the "asleep" notice on the console.
 */
class SleepController extends ClientApiController
{
    public function __construct(
        private SleepPolicy $policy,
        private SleepSettings $settings,
        private PlayerCounter $players,
        private Doorbell $doorbell,
    )
    {
        parent::__construct();
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);

        return new JsonResponse($this->payload($server, SleepServer::query()->where('server_id', $server->id)->first()));
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $data = $request->validate([
            'mode' => 'required|in:plan,on,off',
            'minutes' => 'nullable|integer|min:' . $this->settings->minMinutes() . '|max:' . SleepSettings::MAX_MINUTES,
            'wake_on_join' => 'sometimes|nullable|boolean',
        ]);

        $row = SleepServer::query()->firstOrNew(['server_id' => $server->id]);
        $row->enabled = ['plan' => null, 'on' => true, 'off' => false][$data['mode']];
        $row->minutes = $data['minutes'] ?? null;
        $row->empty_since = null;
        // Wake on join: only touched when sent, and only while the doorbell is available.
        if (array_key_exists('wake_on_join', $data) && $this->doorbell->allowed($server)) {
            $row->wake_on_join = $data['wake_on_join'] === null ? null : (bool) $data['wake_on_join'];
        }
        $row->save();
        Activity::event('server:sleep.updated')->property(array_filter([
            'mode' => $data['mode'],
            'minutes' => $row->minutes,
            'wake_on_join' => array_key_exists('wake_on_join', $data) ? $row->wake_on_join : null,
        ], fn ($v) => $v !== null))->log();

        return new JsonResponse($this->payload($server, $row));
    }

    private function payload(Server $server, ?SleepServer $row): array
    {
        $policy = $this->policy->effective($server, $row);

        return [
            'enabled' => $policy['enabled'],
            'minutes' => $policy['minutes'],
            'source' => $policy['source'],
            'plan_minutes' => $policy['plan_minutes'],
            'mode' => $row?->enabled === null ? 'plan' : ($row->enabled ? 'on' : 'off'),
            'server_minutes' => $row?->minutes,
            'default_minutes' => $this->settings->defaultMinutes(),
            'min_minutes' => $this->settings->minMinutes(),
            'supported' => $this->players->supports($server),
            'sleeping' => (bool) $row?->sleeping,
            'slept_at' => $row?->slept_at?->toAtomString(),
            'empty_since' => $row?->empty_since?->toAtomString(),
            'doorbell' => $this->doorbell->allowed($server) ? [
                'wake_on_join' => $this->doorbell->wakeOnJoin($server, $row),
                'choice' => $row?->wake_on_join,
                'paused_until' => $this->doorbell->paused($row) ? $row->doorbell_paused_until->toAtomString() : null,
                'listening' => $this->doorbell->covers($server, $row),
            ] : null,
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
