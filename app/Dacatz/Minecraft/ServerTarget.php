<?php

namespace Pterodactyl\Dacatz\Minecraft;

use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Marketplace\DestinationResolver;

/**
 * Works out what a Minecraft server runs: its loader (from the egg features,
 * the same way the marketplace does) and the Minecraft version it really runs
 * (VersionDetector: server log, loader files, then the egg variable; "latest"
 * only as a flagged guess).
 */
class ServerTarget
{
    public const MOD_LOADERS = ['fabric', 'quilt', 'forge', 'neoforge'];
    public const PLUGIN_LOADERS = ['paper', 'purpur', 'folia', 'spigot', 'bukkit'];

    public function __construct(private DestinationResolver $resolver, private VersionDetector $detector)
    {
    }

    /**
     * @return array{loader: string|null, kind: 'mod'|'plugin'|null, minecraft: string|null}
     */
    public function detect(Server $server): array
    {
        $server->loadMissing('egg');
        [$loader, $kind] = $this->loaderAndKind($server->egg);

        return ['loader' => $loader, 'kind' => $kind, 'minecraft' => $this->minecraft($server)];
    }

    /** The server's mod/plugin loader (fabric, paper, ...), from its egg's features. */
    public function loader(Server $server): ?string
    {
        $server->loadMissing('egg');

        return $this->loaderAndKind($server->egg)[0];
    }

    public function loaderForEgg(?Egg $egg): ?string
    {
        return $this->loaderAndKind($egg)[0];
    }

    /**
     * For the create screen's version picker: which loader's versions to offer
     * and which egg variable takes the pick. Null for non-Minecraft eggs and
     * eggs whose version an admin locked.
     *
     * @return array{loader: string|null, variable: string}|null
     */
    public function pickerForEgg(Egg $egg): ?array
    {
        $loader = $this->loaderForEgg($egg);
        $features = array_map('strtolower', array_filter((array) ($egg->inherit_features ?? []), 'is_string'));
        if ($loader === null && !in_array('eula', $features, true)) {
            return null;
        }
        $variables = $egg->relationLoaded('variables') ? $egg->variables : $egg->variables()->get();
        foreach (VersionDetector::VARIABLES as $name) {
            $variable = $variables->firstWhere('env_variable', $name);
            if ($variable !== null) {
                return $variable->user_editable ? ['loader' => $loader, 'variable' => $name] : null;
            }
        }

        return null;
    }

    /** @return array{0: string|null, 1: 'mod'|'plugin'|null} */
    private function loaderAndKind(?Egg $egg): array
    {
        $features = array_values(array_filter((array) ($egg?->inherit_features ?? []), 'is_string'));

        foreach ($this->resolver->loaders($features, 'mod') as $candidate) {
            if (in_array($candidate, self::MOD_LOADERS, true)) {
                return [$candidate, 'mod'];
            }
        }
        foreach ($this->resolver->loaders($features, 'plugin') as $candidate) {
            if (in_array($candidate, self::PLUGIN_LOADERS, true)) {
                return [$candidate, 'plugin'];
            }
        }

        return [null, null];
    }

    /** The Minecraft version the server really runs (see VersionDetector). */
    public function minecraft(Server $server): ?string
    {
        return $this->version($server)['version'];
    }

    /** @return array{version: string|null, source: string|null, guessed: bool, detail: string|null} */
    public function version(Server $server): array
    {
        return $this->detector->detect($server, $this->loader($server));
    }
}
