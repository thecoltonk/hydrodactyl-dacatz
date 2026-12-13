<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Client;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Pterodactyl\Dacatz\Minecraft\ServerTarget;
use Pterodactyl\Dacatz\Minecraft\ServerVersion;
use Pterodactyl\Dacatz\Minecraft\VersionDetector;
use Pterodactyl\Dacatz\Minecraft\MinecraftVersions;
use Pterodactyl\Services\Servers\ReinstallServerService;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The Minecraft version a server runs (for the Settings page and the mod
 * installer's version filter) and the version picker.
 */
class MinecraftController extends ClientApiController
{
    public function __construct(
        private ServerTarget $target,
        private VersionDetector $detector,
        private MinecraftVersions $versions,
        private ServerVersion $serverVersion,
    ) {
        parent::__construct();
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse($this->payload($server));
    }

    public function versions(Request $request, Server $server): JsonResponse
    {
        $this->requirePicker($server);
        $loader = $this->target->loader($server);

        return new JsonResponse([
            'loader' => $loader,
            'versions' => $this->versions->list($loader, $request->boolean('snapshots')),
            'latest' => $this->versions->latest($loader),
        ]);
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->requirePicker($server);
        if (!$request->user()->can(Permission::ACTION_STARTUP_UPDATE, $server)) {
            throw new AccessDeniedHttpException('You do not have permission to change this server\'s startup settings.');
        }
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'reinstall' => 'sometimes|boolean',
            'confirm_downgrade' => 'sometimes|boolean',
        ]);
        $version = trim($data['version']);
        $wantsReinstall = (bool) ($data['reinstall'] ?? false);
        if ($wantsReinstall && !$request->user()->can(Permission::ACTION_SETTINGS_REINSTALL, $server)) {
            throw new AccessDeniedHttpException('You do not have permission to reinstall this server.');
        }

        $variable = $this->detector->variable($server);
        if ($variable === null) {
            throw new HttpException(422, 'This server\'s game has no Minecraft version setting.');
        }
        if (!$variable['editable']) {
            throw new HttpException(422, 'An admin has locked this server\'s Minecraft version.');
        }

        $loader = $this->target->loader($server);
        if (strtolower($version) === 'latest') {
            $version = 'latest';
        } else {
            if (!MinecraftVersions::looksLikeVersion($version)) {
                throw new HttpException(422, 'That is not a Minecraft version.');
            }
            if ($this->versions->known($loader, $version) === false) {
                throw new HttpException(422, sprintf('Minecraft %s is not available for %s.', $version, $loader ? ucfirst($loader) : 'this server'));
            }
            $current = $this->detector->detect($server, $loader)['version'];
            if ($current !== null && MinecraftVersions::compare($version, $current) < 0 && !($data['confirm_downgrade'] ?? false)) {
                throw new HttpException(409, sprintf('Going from %s down to %s can break the world. Confirm the downgrade to continue.', $current, $version));
            }
        }

        $before = $variable['value'];
        $this->serverVersion->set($server, $version);
        Activity::event('server:minecraft.version')
            ->property(['variable' => $variable['name'], 'old' => $before, 'new' => $version, 'reinstall' => $wantsReinstall])
            ->log();

        if ($wantsReinstall) {
            app(ReinstallServerService::class)->handle($server);
            Activity::event('server:reinstall')->log();
        }

        return new JsonResponse($this->payload($server->refresh()));
    }

    private function payload(Server $server): array
    {
        $loader = $this->target->loader($server);
        $found = $this->detector->detect($server, $loader);
        $variable = $this->detector->variable($server);

        return [
            'loader' => $loader,
            'version' => $found['version'],
            'source' => $found['source'],
            'guessed' => $found['guessed'],
            'detail' => $found['detail'],
            'variable' => $variable === null ? null : [
                'name' => $variable['name'],
                'value' => $variable['value'],
                'editable' => $variable['editable'],
            ],
            'picker' => $this->serverVersion->enabled($server),
        ];
    }

    private function requirePicker(Server $server): void
    {
        if (!$this->serverVersion->enabled($server)) {
            throw new NotFoundHttpException();
        }
    }
}
