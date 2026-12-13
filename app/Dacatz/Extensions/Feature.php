<?php

namespace Pterodactyl\Dacatz\Extensions;

/**
 * The fork's additions that can be switched on and off from Admin → Extensions.
 */
final class Feature
{
    public const PLAYERS = 'players';
    public const MODPACKS = 'modpacks';
    public const PLANS = 'plans';
    public const CORD = 'cord';
    public const WISARD = 'wisard';
    public const BOX_GUARD = 'box_guard';
    public const AUTO_OPTIMIZE = 'auto_optimize';
    public const AUTO_SLEEP = 'auto_sleep';
    public const DOORBELL = 'doorbell';
    public const MINECRAFT_VERSIONS = 'minecraft_versions';

    /**
     * name, description, and whether access can be limited to some plans.
     * Box guard and Wisard act on the whole panel, so they're all-or-nothing.
     */
    public const CATALOGUE = [
        self::PLAYERS => [
            'name' => 'Player manager',
            'description' => 'Players tab on Minecraft Java servers: player list, moderation, inventories, skins.',
            'per_plan' => true,
        ],
        self::MODPACKS => [
            'name' => 'Modpack installer',
            'description' => 'Modpacks tab and "create from modpack": one-click fresh installs from Modrinth (and CurseForge with an API key).',
            'per_plan' => true,
        ],
        self::PLANS => [
            'name' => 'Resource plans',
            'description' => 'Users with a plan create, resize and delete their own servers. Admins can always resize from the server list.',
            'per_plan' => true,
        ],
        self::CORD => [
            'name' => 'Cord',
            'description' => 'Minecraft ↔ Discord chat bridge through Simple Discord Link, switched on per server.',
            'per_plan' => true,
        ],
        self::WISARD => [
            'name' => 'Wisard',
            'description' => 'Discord bot: staff feed, account linking, DMs, invites and password resets by DM.',
            'per_plan' => false,
        ],
        self::BOX_GUARD => [
            'name' => 'Box guard & monitoring',
            'description' => 'Refuses creates, resizes and starts that would overload a node (RAM reserve, CPU ratio) and alerts on Discord when a node runs hot.',
            'per_plan' => false,
        ],
        self::AUTO_OPTIMIZE => [
            'name' => 'Auto-optimize',
            'description' => 'Adds server-side performance mods (or tunes Paper/Spigot) and container-aware JVM flags after creation and modpack installs.',
            'per_plan' => true,
        ],
        self::AUTO_SLEEP => [
            'name' => 'Auto-sleep',
            'description' => 'Stops empty Minecraft servers after a while; wake them from the panel or Discord.',
            'per_plan' => true,
        ],
        self::DOORBELL => [
            'name' => 'Wake on join (doorbell)',
            'description' => 'A small daemon on each node holds sleeping servers\' ports, shows "sleeping" in the server list, and wakes the server when someone joins. Needs Auto-sleep.',
            'per_plan' => true,
        ],
        self::MINECRAFT_VERSIONS => [
            'name' => 'Minecraft version picker',
            'description' => 'Pick the Minecraft version when creating a server and change it from Settings. "Latest" is pinned to the real version once the server installs.',
            'per_plan' => true,
        ],
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }

    public static function exists(string $key): bool
    {
        return isset(self::CATALOGUE[$key]);
    }

    public static function perPlan(string $key): bool
    {
        return (bool) (self::CATALOGUE[$key]['per_plan'] ?? false);
    }
}
