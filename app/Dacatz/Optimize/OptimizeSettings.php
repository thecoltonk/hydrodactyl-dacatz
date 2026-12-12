<?php

namespace Pterodactyl\Dacatz\Optimize;

use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Auto-optimize admin settings (settings::dacatz:optimize:*), including the
 * curated performance-mod list.
 */
class OptimizeSettings
{
    public const PREFIX = 'settings::dacatz:optimize:';

    /**
     * Server-side performance mods per loader family, as Modrinth slugs.
     * "skip_if": don't add this mod when one of these is already there (or was
     * added earlier in the same run), e.g. Lithium and its Forge port Canary.
     */
    public const DEFAULT_MODS = [
        'fabric' => [
            ['slug' => 'lithium', 'name' => 'Lithium', 'skip_if' => ['canary', 'radium']],
            ['slug' => 'ferrite-core', 'name' => 'FerriteCore'],
            ['slug' => 'modernfix', 'name' => 'ModernFix'],
            ['slug' => 'krypton', 'name' => 'Krypton'],
            ['slug' => 'c2me-fabric', 'name' => 'C2ME', 'skip_if' => ['c2me']],
            ['slug' => 'scalablelux', 'name' => 'ScalableLux', 'skip_if' => ['starlight', 'phosphor']],
            ['slug' => 'chunky', 'name' => 'Chunky'],
        ],
        'forge' => [
            ['slug' => 'ferrite-core', 'name' => 'FerriteCore'],
            ['slug' => 'modernfix', 'name' => 'ModernFix'],
            ['slug' => 'lithium', 'name' => 'Lithium', 'skip_if' => ['canary', 'radium']],
            ['slug' => 'canary', 'name' => 'Canary', 'skip_if' => ['lithium', 'radium']],
            ['slug' => 'chunky', 'name' => 'Chunky'],
        ],
    ];

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    /** New servers get auto-optimize switched on (owners can turn it off). */
    public function defaultOn(): bool
    {
        return $this->raw('default_on') !== 'false';
    }

    public function jvmFlags(): bool
    {
        return $this->raw('jvm_flags') !== 'false';
    }

    public function simulationDistance(): bool
    {
        return $this->raw('simulation_distance') !== 'false';
    }

    public function paperTuning(): bool
    {
        return $this->raw('paper_tuning') !== 'false';
    }

    /** Chunky pregen radius in blocks on first boot; 0 = off. */
    public function pregenRadius(): int
    {
        $value = $this->raw('pregen_radius');

        return $value === null || !is_numeric($value) ? 1000 : max(0, min(50000, (int) $value));
    }

    /**
     * @return array{fabric: array<int, array{slug: string, name: string, skip_if: string[]}>, forge: array<int, array{slug: string, name: string, skip_if: string[]}>}
     */
    public function mods(): array
    {
        $decoded = json_decode((string) $this->raw('mods'), true);

        return self::normalizeMods(is_array($decoded) ? $decoded : self::DEFAULT_MODS) ?? self::normalizeMods(self::DEFAULT_MODS);
    }

    /** The list for one loader: Fabric/Quilt share one, Forge/NeoForge the other. */
    public function modsFor(string $loader): array
    {
        $family = in_array($loader, ['fabric', 'quilt'], true) ? 'fabric' : 'forge';

        return $this->mods()[$family];
    }

    /**
     * Validate an admin-supplied list. Returns null when it isn't usable.
     */
    public static function normalizeMods(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $result = [];
        foreach (['fabric', 'forge'] as $family) {
            $entries = $value[$family] ?? [];
            if (!is_array($entries) || count($entries) > 50) {
                return null;
            }
            $result[$family] = [];
            foreach ($entries as $entry) {
                if (is_string($entry)) {
                    $entry = ['slug' => $entry];
                }
                $slug = is_array($entry) ? ($entry['slug'] ?? null) : null;
                if (!is_string($slug) || !preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $slug)) {
                    return null;
                }
                $skip = array_values(array_filter((array) ($entry['skip_if'] ?? []), fn ($s) => is_string($s) && preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $s)));
                $result[$family][] = [
                    'slug' => $slug,
                    'name' => is_string($entry['name'] ?? null) && $entry['name'] !== '' ? mb_substr($entry['name'], 0, 64) : $slug,
                    'skip_if' => $skip,
                ];
            }
        }

        return $result;
    }

    public function save(array $values): void
    {
        foreach (['default_on', 'jvm_flags', 'simulation_distance', 'paper_tuning'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $this->settings->set(self::PREFIX . $flag, $values[$flag] ? 'true' : 'false');
            }
        }
        if (array_key_exists('pregen_radius', $values)) {
            $this->settings->set(self::PREFIX . 'pregen_radius', (string) (int) $values['pregen_radius']);
        }
        if (array_key_exists('mods', $values)) {
            $this->settings->set(self::PREFIX . 'mods', json_encode($values['mods']));
        }
        $this->cache = null;
    }

    private function raw(string $key): ?string
    {
        if ($this->cache === null) {
            $this->cache = [];
            try {
                foreach (\Pterodactyl\Models\Setting::query()->where('key', 'like', self::PREFIX . '%')->get() as $row) {
                    $this->cache[substr($row->key, strlen(self::PREFIX))] = (string) $row->value;
                }
            } catch (\Illuminate\Database\QueryException) {
            }
        }

        return $this->cache[$key] ?? null;
    }
}
