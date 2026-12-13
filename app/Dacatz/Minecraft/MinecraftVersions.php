<?php

namespace Pterodactyl\Dacatz\Minecraft;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * The Minecraft versions a loader can run, newest first, from the loader's
 * own source: the Paper API (Paper, Folia), the Purpur API, Fabric/Quilt
 * meta, Forge/NeoForge maven metadata, otherwise Modrinth's game version
 * list. Cached for an hour; a failed fetch isn't cached.
 */
class MinecraftVersions
{
    public const CACHE_SECONDS = 3600;

    public const PAPER = 'https://fill.papermc.io/v3/projects/';
    public const PURPUR = 'https://api.purpurmc.org/v2/purpur';
    public const FABRIC = 'https://meta.fabricmc.net/v2/versions/game';
    public const QUILT = 'https://meta.quiltmc.org/v3/versions/game';
    public const FORGE = 'https://maven.minecraftforge.net/net/minecraftforge/forge/maven-metadata.xml';
    public const NEOFORGE = 'https://maven.neoforged.net/releases/net/neoforged/neoforge/maven-metadata.xml';
    public const MODRINTH = 'https://api.modrinth.com/v2/tag/game_version';

    /** Release ids ("1.21.11", "26.4") and the pre-release forms loaders publish. */
    private const RELEASE = '/\A\d+\.\d+(?:\.\d+)?\z/';
    private const VERSIONISH = '/\A(?:\d+\.\d+(?:\.\d+)?(?:-(?:pre|rc|snapshot)-?\d+)?|\d{2}w\d{2}[a-z])\z/i';

    /**
     * @return list<array{id: string, type: 'release'|'snapshot'}> newest first
     */
    public function list(?string $loader, bool $snapshots = false): array
    {
        $all = $this->all($this->source($loader));

        return $snapshots ? $all : array_values(array_filter($all, fn ($v) => $v['type'] === 'release'));
    }

    /** The newest release this loader can run (what "latest" means for it right now). */
    public function latest(?string $loader): ?string
    {
        $releases = $this->list($loader);
        if ($releases === [] && $this->source($loader) !== 'modrinth') {
            $releases = $this->list(null);
        }

        return $releases[0]['id'] ?? null;
    }

    /** Is this one of the loader's versions (snapshots included)? Unknown when the list can't be fetched. */
    public function known(?string $loader, string $version): ?bool
    {
        $all = $this->list($loader, true);
        if ($all === []) {
            return null;
        }

        return in_array($version, array_column($all, 'id'), true);
    }

    public static function looksLikeVersion(string $value): bool
    {
        return (bool) preg_match(self::VERSIONISH, trim($value));
    }

    public static function isRelease(string $value): bool
    {
        return (bool) preg_match(self::RELEASE, $value);
    }

    /**
     * Order two version ids: negative when $a is older. Pre-releases sort just
     * before their release. Weekly snapshots ("25w14a") can't be placed and
     * compare equal to anything.
     */
    public static function compare(string $a, string $b): int
    {
        $parse = function (string $v): ?array {
            if (!preg_match('/\A(\d+(?:\.\d+)*)(?:-(?:pre|rc|snapshot)-?(\d+))?\z/i', $v, $m)) {
                return null;
            }
            $parts = array_map('intval', explode('.', $m[1]));

            return [array_pad($parts, 3, 0), isset($m[2]) ? (int) $m[2] : PHP_INT_MAX];
        };
        $x = $parse($a);
        $y = $parse($b);
        if ($x === null || $y === null) {
            return 0;
        }

        return [$x[0], $x[1]] <=> [$y[0], $y[1]];
    }

    public function forget(?string $loader = null): void
    {
        foreach ($loader === null ? ['paper', 'folia', 'purpur', 'fabric', 'quilt', 'forge', 'neoforge', 'modrinth'] : [$this->source($loader)] as $source) {
            Cache::forget(self::cacheKey($source));
        }
    }

    public function source(?string $loader): string
    {
        return match (strtolower((string) $loader)) {
            'paper', 'spigot', 'bukkit' => 'paper',
            'folia' => 'folia',
            'purpur' => 'purpur',
            'fabric' => 'fabric',
            'quilt' => 'quilt',
            'forge' => 'forge',
            'neoforge' => 'neoforge',
            default => 'modrinth',
        };
    }

    private static function cacheKey(string $source): string
    {
        return 'dacatz:minecraft-versions:' . $source;
    }

    /** @return list<array{id: string, type: 'release'|'snapshot'}> */
    private function all(string $source): array
    {
        $key = self::cacheKey($source);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $list = $this->fetch($source);
        } catch (\Throwable $exception) {
            Log::info('Could not fetch Minecraft versions', ['source' => $source, 'error' => $exception->getMessage()]);

            return [];
        }
        if ($list !== []) {
            Cache::put($key, $list, self::CACHE_SECONDS);
        }

        return $list;
    }

    /** @return list<array{id: string, type: 'release'|'snapshot'}> */
    private function fetch(string $source): array
    {
        $ids = [];
        switch ($source) {
            case 'paper':
            case 'folia':
                foreach ((array) ($this->json(self::PAPER . $source)['versions'] ?? []) as $group) {
                    foreach ((array) $group as $id) {
                        $ids[] = ['id' => (string) $id, 'type' => null];
                    }
                }

                return $this->sorted($ids);
            case 'purpur':
                foreach ((array) ($this->json(self::PURPUR)['versions'] ?? []) as $id) {
                    $ids[] = ['id' => (string) $id, 'type' => null];
                }

                return $this->sorted($ids);
            case 'fabric':
            case 'quilt':
                foreach ($this->json($source === 'fabric' ? self::FABRIC : self::QUILT) as $row) {
                    if (is_array($row) && is_string($row['version'] ?? null)) {
                        $ids[] = ['id' => $row['version'], 'type' => !empty($row['stable']) ? 'release' : 'snapshot'];
                    }
                }

                return $this->clean($ids); // meta lists newest first, snapshots in between
            case 'forge':
            case 'neoforge':
                foreach ($this->maven($source === 'forge' ? self::FORGE : self::NEOFORGE) as $build) {
                    $id = $source === 'forge' ? self::forgeMinecraft($build) : self::neoforgeMinecraft($build);
                    if ($id !== null) {
                        $ids[] = ['id' => $id, 'type' => null];
                    }
                }

                return $this->sorted($ids);
            default:
                foreach ($this->json(self::MODRINTH) as $row) {
                    $type = is_array($row) ? ($row['version_type'] ?? null) : null;
                    if (is_string($row['version'] ?? null) && in_array($type, ['release', 'snapshot'], true)) {
                        $ids[] = ['id' => $row['version'], 'type' => $type];
                    }
                }

                return $this->clean($ids);
        }
    }

    /** "1.20.1-47.2.0" → "1.20.1" */
    public static function forgeMinecraft(string $build): ?string
    {
        $id = explode('-', $build)[0];

        return preg_match('/\A\d+\.\d+(?:\.\d+)?(?:_pre\d+)?\z/', $id) ? str_replace('_pre', '-pre', $id) : null;
    }

    /** "21.1.77" → "1.21.1", "20.4.80-beta" → "1.20.4", "21.0.1" → "1.21", "26.1.0.5" → "26.1" */
    public static function neoforgeMinecraft(string $build): ?string
    {
        if (!preg_match('/\A(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?/', $build, $m)) {
            return null;
        }
        if ((int) $m[1] >= 25) {
            // Year-based Minecraft versions: NeoForge "<year>.<drop>.<hotfix>.<build>".
            return isset($m[4]) && (int) $m[3] > 0 ? "{$m[1]}.{$m[2]}.{$m[3]}" : "{$m[1]}.{$m[2]}";
        }

        return (int) $m[2] === 0 ? "1.{$m[1]}" : "1.{$m[1]}.{$m[2]}";
    }

    /** @param list<array{id: string, type: string|null}> $ids */
    private function sorted(array $ids): array
    {
        $ids = $this->clean($ids);
        usort($ids, fn ($a, $b) => self::compare($b['id'], $a['id']));

        return $ids;
    }

    /**
     * Drop duplicates and anything that isn't a version id; fill in the type.
     *
     * @param list<array{id: string, type: string|null}> $ids
     *
     * @return list<array{id: string, type: 'release'|'snapshot'}>
     */
    private function clean(array $ids): array
    {
        $out = [];
        foreach ($ids as $row) {
            $id = trim($row['id']);
            if (isset($out[$id]) || !self::looksLikeVersion($id)) {
                continue;
            }
            $out[$id] = ['id' => $id, 'type' => $row['type'] ?? (self::isRelease($id) ? 'release' : 'snapshot')];
        }

        return array_values($out);
    }

    private function json(string $url): array
    {
        $response = $this->http()->acceptJson()->get($url);
        $response->throw();

        return (array) ($response->json() ?? []);
    }

    /** @return string[] */
    private function maven(string $url): array
    {
        $response = $this->http()->get($url);
        $response->throw();
        preg_match_all('#<version>([^<]+)</version>#', $response->body(), $m);

        return array_reverse($m[1]); // maven lists oldest first
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders(['User-Agent' => 'hydrodactyl/' . config('app.version', 'unknown') . ' minecraft-versions (hydrodactyl.dev)'])
            ->timeout(15);
    }
}
