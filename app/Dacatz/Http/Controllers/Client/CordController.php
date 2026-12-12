<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Client;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Cord\CordConfig;
use Pterodactyl\Dacatz\Cord\CordSettings;
use Pterodactyl\Dacatz\Cord\CordException;
use Pterodactyl\Dacatz\Cord\CordInstaller;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cord on the server's Settings page: turn the Discord chat bridge on or off
 * and override the channel/name for this server. Owners and admins only.
 */
class CordController extends ClientApiController
{
    public function __construct(
        private CordSettings $settings,
        private CordConfig $config,
        private CordInstaller $installer,
    ) {
        parent::__construct();
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);

        return new JsonResponse($this->payload($server, CordServer::for($server)));
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->authorizeOwner($request, $server);
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'channel_id' => ['nullable', 'string', 'regex:/\A\d{5,32}\z/'],
            'server_name' => 'nullable|string|max:64',
        ], ['channel_id.regex' => 'The channel ID is the long number Discord shows under "Copy Channel ID".']);

        $cord = CordServer::for($server);
        if ($cord->busy()) {
            throw new HttpException(409, 'Cord is still being set up or removed on this server. Give it a minute.');
        }

        $enabled = (bool) $data['enabled'];
        $channel = trim((string) ($data['channel_id'] ?? '')) ?: null;
        $name = trim((string) ($data['server_name'] ?? '')) ?: null;
        $overridesChanged = $cord->channel_id !== $channel || $cord->server_name !== $name;

        if ($enabled) {
            if (!$this->settings->hasToken()) {
                throw new HttpException(422, 'Cord isn\'t set up yet: an admin needs to add the bot token.');
            }
            if (($channel ?? $this->settings->channelId()) === '') {
                throw new HttpException(422, 'Enter the Discord channel ID to bridge chat into.');
            }
            if (!$cord->enabled || $cord->status === CordServer::STATUS_FAILED) {
                try {
                    $this->installer->target($server);
                } catch (CordException $exception) {
                    throw new HttpException(422, $exception->getMessage());
                }
            }
        }

        $wasEnabled = $cord->enabled;
        $wasFailed = $cord->status === CordServer::STATUS_FAILED;
        $cord->fill(['channel_id' => $channel, 'server_name' => $name]);
        $cord->enabled = $enabled;

        if ($enabled && (!$wasEnabled || $wasFailed)) {
            $cord->forceFill(['status' => CordServer::STATUS_INSTALLING, 'error' => null])->save();
            Activity::event('server:cord.enabled')->log();
            CordJob::dispatch($server->id, CordJob::ENABLE);
        } elseif (!$enabled && ($wasEnabled || ($wasFailed && $cord->exists))) {
            $cord->forceFill(['status' => CordServer::STATUS_REMOVING, 'error' => null])->save();
            Activity::event('server:cord.disabled')->log();
            CordJob::dispatch($server->id, CordJob::DISABLE);
        } else {
            $cord->save();
            if ($enabled && $overridesChanged) {
                Activity::event('server:cord.updated')->log();
                CordJob::dispatch($server->id, CordJob::CONFIG);
            }
        }

        return new JsonResponse($this->payload($server, $cord->refresh()));
    }

    private function payload(Server $server, CordServer $cord): array
    {
        try {
            $this->installer->target($server);
            $unsupported = null;
        } catch (CordException $exception) {
            $unsupported = $exception->getMessage();
        }

        return [
            'configured' => $this->settings->hasToken(),
            'unsupported' => $unsupported,
            'primary' => $this->config->isPrimary($server),
            'defaults' => [
                'channel_id' => $this->settings->channelId(),
                'server_name' => $this->settings->serverName(),
            ],
            'cord' => [
                'enabled' => (bool) $cord->enabled,
                'status' => $cord->status,
                'error' => $cord->error,
                'channel_id' => $cord->channel_id,
                'server_name' => $cord->server_name,
                'jar' => $cord->jar,
                'minecraft' => $cord->minecraft,
                'loader' => $cord->loader,
            ],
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
