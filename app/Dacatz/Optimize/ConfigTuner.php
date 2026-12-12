<?php

namespace Pterodactyl\Dacatz\Optimize;

use Symfony\Component\Yaml\Yaml;
use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Container-aware config tweaks: simulation-distance from the CPU limit, and
 * entity/despawn tuning on Paper/Spigot (no mods there).
 */
class ConfigTuner
{
    public const PROPERTIES = 'server.properties';
    public const SPIGOT = 'spigot.yml';
    public const PAPER_WORLD = 'config/paper-world-defaults.yml';

    /** spigot.yml: world-settings.default.* */
    public const SPIGOT_VALUES = [
        'entity-activation-range' => [
            'animals' => 16,
            'monsters' => 24,
            'raiders' => 48,
            'misc' => 8,
            'water' => 8,
            'villagers' => 16,
            'flying-monsters' => 48,
        ],
        'merge-radius' => ['item' => 3.5, 'exp' => 4.0],
    ];

    /** config/paper-world-defaults.yml */
    public const PAPER_VALUES = [
        'entities' => [
            'spawning' => [
                'despawn-ranges' => [
                    'ambient' => ['soft' => 28, 'hard' => 96],
                    'axolotls' => ['soft' => 28, 'hard' => 96],
                    'creature' => ['soft' => 28, 'hard' => 96],
                    'misc' => ['soft' => 28, 'hard' => 96],
                    'monster' => ['soft' => 28, 'hard' => 96],
                    'underground_water_creature' => ['soft' => 28, 'hard' => 96],
                    'water_ambient' => ['soft' => 28, 'hard' => 64],
                    'water_creature' => ['soft' => 28, 'hard' => 96],
                ],
            ],
        ],
        'environment' => ['optimize-explosions' => true],
        'collisions' => ['max-entity-collisions' => 4],
        'tick-rates' => ['mob-spawner' => 2],
    ];

    public function __construct(private ServerFiles $files)
    {
    }

    /** Vanilla default is 10; fewer cores get a shorter simulation distance. */
    public static function simulationDistanceFor(int $cpuPercent): ?int
    {
        if ($cpuPercent <= 0) {
            return null; // unlimited CPU: leave it alone
        }
        $cores = $cpuPercent / 100;

        return match (true) {
            $cores <= 1 => 5,
            $cores <= 2 => 6,
            $cores <= 3 => 7,
            $cores <= 4 => 8,
            $cores <= 6 => 9,
            default => 10,
        };
    }

    /** Set simulation-distance in server.properties (created if missing; Minecraft fills in the rest). */
    public function simulationDistance(Server $server): ?int
    {
        $distance = self::simulationDistanceFor((int) $server->cpu);
        if ($distance === null) {
            return null;
        }
        $current = $this->files->read($server, self::PROPERTIES) ?? '';
        $this->files->write($server, self::PROPERTIES, self::setProperty($current, 'simulation-distance', (string) $distance));

        return $distance;
    }

    public static function setProperty(string $contents, string $key, string $value): string
    {
        $pattern = '/^' . preg_quote($key, '/') . '\s*=.*$/m';
        if (preg_match($pattern, $contents)) {
            return (string) preg_replace($pattern, $key . '=' . $value, $contents, 1);
        }

        return rtrim($contents, "\r\n") . ($contents === '' ? '' : "\n") . $key . '=' . $value . "\n";
    }

    /**
     * Tune spigot.yml and paper-world-defaults.yml. Both only exist after the
     * first start; returns which files were changed (empty when none exist yet).
     *
     * @return string[]
     */
    public function paper(Server $server): array
    {
        $changed = [];
        $spigot = $this->yaml($server, self::SPIGOT);
        if ($spigot !== null) {
            $defaults = (array) ($spigot['world-settings']['default'] ?? []);
            $spigot['world-settings']['default'] = array_replace_recursive($defaults, self::SPIGOT_VALUES);
            $this->files->write($server, self::SPIGOT, Yaml::dump($spigot, 8, 2));
            $changed[] = self::SPIGOT;
        }
        $paper = $this->yaml($server, self::PAPER_WORLD);
        if ($paper !== null) {
            $this->files->write($server, self::PAPER_WORLD, Yaml::dump(array_replace_recursive($paper, self::PAPER_VALUES), 8, 2));
            $changed[] = self::PAPER_WORLD;
        }

        return $changed;
    }

    private function yaml(Server $server, string $path): ?array
    {
        $contents = $this->files->read($server, $path);
        if ($contents === null || trim($contents) === '') {
            return null;
        }
        try {
            $parsed = Yaml::parse($contents);
        } catch (ParseException) {
            return null;
        }

        return is_array($parsed) ? $parsed : null;
    }
}
