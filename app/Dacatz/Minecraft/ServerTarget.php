<?php

namespace Pterodactyl\Dacatz\Minecraft;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Modpacks\ModrinthModpacks;
use Pterodactyl\Services\Modpacks\ModpackException;
use Pterodactyl\Services\Marketplace\DestinationResolver;

/**
 * Works out what a Minecraft server runs: its loader (from the egg features,
 * the same way the marketplace does) and its Minecraft version (from the egg
 * variables the modpack installer sets; "latest" resolves to the newest
 * release Modrinth knows about).
 */
class ServerTarget
{
    public const MOD_LOADERS = ['fabric', 'quilt', 'forge', 'neoforge'];
    public const PLUGIN_LOADERS = ['paper', 'purpur', 'folia', 'spigot', 'bukkit'];

    private const VERSION_VARIABLES = ['MINECRAFT_VERSION', 'MC_VERSION', 'VERSION'];

    public function __construct(private DestinationResolver $resolver, private ModrinthModpacks $modrinth)
    {
    }

    /**
     * @return array{loader: string|null, kind: 'mod'|'plugin'|null, minecraft: string|null}
     */
    public function detect(Server $server): array
    {
        $server->loadMissing('egg');
        $features = array_values(array_filter((array) ($server->egg?->inherit_features ?? []), 'is_string'));

        $loader = null;
        $kind = null;
        foreach ($this->resolver->loaders($features, 'mod') as $candidate) {
            if (in_array($candidate, self::MOD_LOADERS, true)) {
                [$loader, $kind] = [$candidate, 'mod'];
                break;
            }
        }
        if ($loader === null) {
            foreach ($this->resolver->loaders($features, 'plugin') as $candidate) {
                if (in_array($candidate, self::PLUGIN_LOADERS, true)) {
                    [$loader, $kind] = [$candidate, 'plugin'];
                    break;
                }
            }
        }

        return ['loader' => $loader, 'kind' => $kind, 'minecraft' => $this->minecraft($server)];
    }

    public function minecraft(Server $server): ?string
    {
        $values = [];
        foreach ($server->variables()->get() as $variable) {
            $values[$variable->env_variable] = trim((string) ($variable->server_value ?? $variable->default_value ?? ''));
        }
        foreach (self::VERSION_VARIABLES as $name) {
            $value = $values[$name] ?? '';
            if ($value === '') {
                continue;
            }
            if (strtolower($value) === 'latest') {
                return $this->latestRelease();
            }
            if (preg_match('/\A[0-9A-Za-z][0-9A-Za-z.\-_]{0,31}\z/', $value)) {
                return $value;
            }
        }

        return null;
    }

    private function latestRelease(): ?string
    {
        try {
            foreach ($this->modrinth->api('/tag/game_version') as $row) {
                if (is_array($row) && ($row['version_type'] ?? null) === 'release' && is_string($row['version'] ?? null)) {
                    return $row['version'];
                }
            }
        } catch (ModpackException) {
        }

        return null;
    }
}
