<?php

namespace Pterodactyl\Dacatz\Minecraft;

use Pterodactyl\Models\Server;
use Pterodactyl\Facades\Activity;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Writes a server's Minecraft version into its egg variable: the version
 * picker, and pinning "latest" to the real version once the server installs
 * (so "latest" doesn't silently move to a newer release later).
 */
class ServerVersion
{
    public function __construct(
        private VersionDetector $detector,
        private ServerTarget $target,
        private MinecraftVersions $versions,
        private ExtensionManager $extensions,
    ) {
    }

    public function enabled(Server $server): bool
    {
        return $this->extensions->allowsForServer(Feature::MINECRAFT_VERSIONS, $server);
    }

    /** Set the version variable ("latest" or a version id). Returns the variable name, or null when there is none. */
    public function set(Server $server, string $value): ?string
    {
        $variable = $this->detector->variable($server);
        if ($variable === null) {
            return null;
        }
        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable['id']],
            ['variable_value' => $value],
        );
        $this->detector->forget($server);

        return $variable['name'];
    }

    /**
     * After an install: if the version variable says "latest", write back what
     * "latest" means for the loader right now, which is what the install script
     * just downloaded. Not the server's files: after a reinstall the old log and
     * loader files are still there until the first boot, and would pin the
     * version it ran before.
     */
    public function pin(Server $server): ?string
    {
        $this->detector->forget($server);
        if (!$this->enabled($server)) {
            return null;
        }
        $variable = $this->detector->variable($server);
        if ($variable === null || strtolower($variable['value']) !== 'latest') {
            return null;
        }
        $version = $this->versions->latest($this->target->loader($server));
        if ($version === null) {
            Log::info('Could not pin the Minecraft version after install', ['server_id' => $server->id]);

            return null;
        }
        $this->set($server, $version);
        Activity::event('server:minecraft.pinned')->subject($server)
            ->property(['variable' => $variable['name'], 'version' => $version])
            ->log();

        return $version;
    }
}
