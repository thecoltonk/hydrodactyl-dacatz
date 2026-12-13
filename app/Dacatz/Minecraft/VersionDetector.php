<?php

namespace Pterodactyl\Dacatz\Minecraft;

use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Dacatz\Daemon\ServerFiles;

/**
 * The Minecraft version a server actually runs. The egg variable often says
 * "latest", which only meant "newest when it was installed"; resolving it
 * today gives the wrong answer (26.4 for a server that runs 1.21.11). So ask
 * the server's files first, in this order:
 *
 *  1. logs/latest.log: "Starting minecraft server version X" (first ~200 lines);
 *  2. loader files: Paper/Purpur version_history.json "(MC: X)"; Forge/NeoForge
 *     libraries/net/minecraft/server/X; Fabric/Quilt .fabric/server/X-server.jar
 *     or fabric-server-launcher.properties; the vanilla versions/X folder; or
 *     version.json inside the server jar;
 *  3. the egg variable, when it holds a real version;
 *  4. "latest" resolved against the loader's version list: a guess, flagged so
 *     the UI can say so.
 *
 * Files older than the last (re)install are ignored: until the first boot
 * after a reinstall, the old log and loader files still describe the version
 * the server ran before.
 *
 * Cached per server until reinstall, modpack install or version change
 * (forget()), or until the variable's value changes.
 */
class VersionDetector
{
    public const SOURCE_LOG = 'log';
    public const SOURCE_FILES = 'files';
    public const SOURCE_VARIABLE = 'variable';
    public const SOURCE_LATEST = 'latest';

    /** Egg variables that hold the Minecraft version, most specific first. */
    public const VARIABLES = ['MINECRAFT_VERSION', 'MC_VERSION', 'VANILLA_VERSION', 'VERSION'];

    private const LOG_LINES = 200;
    private const LOG_BYTES = 256 * 1024;
    /** Biggest server jar we'll download just to read version.json out of it. */
    private const JAR_BYTES = 96 * 1024 * 1024;

    /** Install scripts take a while: files written this long before installed_at still count. */
    private const INSTALL_SLACK_SECONDS = 900;

    private const CONFIDENT_TTL = 6 * 3600;
    private const GUESS_TTL = 300;

    public function __construct(private ServerFiles $files, private MinecraftVersions $versions)
    {
    }

    /**
     * @return array{version: string|null, source: string|null, guessed: bool, detail: string|null}
     */
    public function detect(Server $server, ?string $loader, bool $fresh = false): array
    {
        $variable = $this->variable($server);
        $key = sprintf(
            'dacatz:minecraft-version:%d:%d:%s',
            $server->id,
            (int) Cache::get(self::generationKey($server), 0),
            sha1(($variable['name'] ?? '') . '=' . ($variable['value'] ?? '') . '|' . $loader),
        );
        if (!$fresh) {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $result = $this->find($server, $loader, $variable);
        if ($result['version'] !== null) {
            Cache::put($key, $result, $result['guessed'] ? self::GUESS_TTL : self::CONFIDENT_TTL);
        }

        return $result;
    }

    /** Forget what we know about this server (reinstall, modpack install, version change). */
    public function forget(Server $server): void
    {
        $key = self::generationKey($server);
        Cache::forever($key, (int) Cache::get($key, 0) + 1);
    }

    /**
     * The egg variable that holds the server's Minecraft version.
     *
     * @return array{name: string, value: string, editable: bool, id: int}|null
     */
    public function variable(Server $server): ?array
    {
        $found = [];
        foreach ($server->variables()->get() as $variable) {
            $found[$variable->env_variable] = $variable;
        }
        foreach (self::VARIABLES as $name) {
            if (isset($found[$name])) {
                $variable = $found[$name];

                return [
                    'id' => (int) $variable->id,
                    'name' => $name,
                    'value' => trim((string) ($variable->server_value ?? $variable->default_value ?? '')),
                    'editable' => (bool) $variable->user_editable,
                ];
            }
        }

        return null;
    }

    /**
     * @param array{name: string, value: string}|null $variable
     *
     * @return array{version: string|null, source: string|null, guessed: bool, detail: string|null}
     */
    private function find(Server $server, ?string $loader, ?array $variable): array
    {
        $found = fn (string $version, string $source, string $detail) => ['version' => $version, 'source' => $source, 'guessed' => false, 'detail' => $detail];

        $log = $this->fromLog($server);
        if ($log !== null) {
            return $found($log, self::SOURCE_LOG, 'logs/latest.log');
        }
        $files = $this->fromFiles($server, $loader);
        if ($files !== null) {
            return $found($files[0], self::SOURCE_FILES, $files[1]);
        }

        $value = $variable['value'] ?? '';
        if ($value !== '' && strtolower($value) !== 'latest' && MinecraftVersions::looksLikeVersion($value)) {
            return $found($value, self::SOURCE_VARIABLE, $variable['name']);
        }

        // "latest" (or nothing): the newest release this loader runs right now. A guess.
        $latest = $this->versions->latest($loader);

        return [
            'version' => $latest,
            'source' => $latest === null ? null : self::SOURCE_LATEST,
            'guessed' => $latest !== null,
            'detail' => $variable === null ? null : $variable['name'] . '=' . ($value === '' ? '(empty)' : $value),
        ];
    }

    public function fromLog(Server $server): ?string
    {
        if (!$this->fresh($server, 'logs', 'latest.log')) {
            return null;
        }
        $text = $this->files->read($server, 'logs/latest.log', self::LOG_BYTES);
        if (!is_string($text) || $text === '') {
            return null;
        }
        $head = implode("\n", array_slice(explode("\n", $text), 0, self::LOG_LINES));
        if (preg_match('/Starting minecraft server version (\S+)/i', $head, $m) && MinecraftVersions::looksLikeVersion($m[1])) {
            return $m[1];
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null version and where it was found */
    public function fromFiles(Server $server, ?string $loader): ?array
    {
        $loader = strtolower((string) $loader);

        if (in_array($loader, ['paper', 'purpur', 'folia', 'spigot', 'bukkit'], true)) {
            $history = json_decode((string) $this->files->read($server, 'version_history.json', 64 * 1024), true);
            if (is_array($history) && $this->fresh($server, '', 'version_history.json') && preg_match('/\(MC: ([^)\s]+)\)/', (string) ($history['currentVersion'] ?? ''), $m)
                && MinecraftVersions::looksLikeVersion($m[1])) {
                return [$m[1], 'version_history.json'];
            }
            // Paperclip keeps the Mojang jar it patched: cache/mojang_X.jar.
            $hit = $this->newestName($server, 'cache', '/\Amojang_(.+)\.jar\z/');
            if ($hit !== null) {
                return [$hit, 'cache/mojang_' . $hit . '.jar'];
            }
        }

        if (in_array($loader, ['forge', 'neoforge'], true)) {
            $hit = $this->newestName(
                $server,
                'libraries/net/minecraft/server',
                '/\A(\d+\.\d+(?:\.\d+)?(?:-(?:pre|rc)\d+)?)(?:-\d{8}\.\d{6})?\z/',
            );
            if ($hit !== null) {
                return [$hit, 'libraries/net/minecraft/server/'];
            }
        }

        if (in_array($loader, ['fabric', 'quilt'], true)) {
            foreach (['.fabric/server', '.quilt/server'] as $dir) {
                $hit = $this->newestName($server, $dir, '/\A(.+)-server\.jar\z/')
                    ?? $this->newestName($server, $dir, '/\A(?:fabric|quilt)-loader-server-.+-minecraft-(.+)\.jar\z/');
                if ($hit !== null) {
                    return [$hit, $dir . '/'];
                }
            }
        }

        // The vanilla bundler (1.18+, Paper too) unpacks into versions/X/.
        $hit = $this->newestName($server, 'versions', '/\A(.+)\z/');
        if ($hit !== null) {
            return [$hit, 'versions/' . $hit . '/'];
        }

        // Last resort: version.json inside the server jar.
        $jar = 'server.jar';
        $properties = (string) $this->files->read($server, 'fabric-server-launcher.properties', 16 * 1024);
        if (preg_match('/^serverJar=(.+)$/m', $properties, $m) && preg_match('/\A[\w.\-]+\.jar\z/', trim($m[1]))) {
            $jar = trim($m[1]);
        }
        $version = $this->fromJar($server, $jar);

        return $version === null ? null : [$version, $jar . '!/version.json'];
    }

    private function fromJar(Server $server, string $jar): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        try {
            $size = null;
            foreach ($this->files->list($server, '/') as $entry) {
                if (is_array($entry) && ($entry['name'] ?? null) === $jar) {
                    $size = isset($entry['size']) ? (int) $entry['size'] : null;
                }
            }
            if ($size !== null && $size > self::JAR_BYTES) {
                return null;
            }
            $bytes = $this->files->read($server, $jar, self::JAR_BYTES);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($bytes) || !str_starts_with($bytes, "PK")) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'dzjar');
        try {
            file_put_contents($path, $bytes);
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                return null;
            }
            $json = json_decode((string) $zip->getFromName('version.json'), true);
            $zip->close();
            $id = is_array($json) ? (string) ($json['id'] ?? $json['name'] ?? '') : '';

            return MinecraftVersions::looksLikeVersion($id) ? $id : null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Of the entries in $directory matching $pattern (group 1 = version) and
     * written since the last install, the newest version.
     */
    private function newestName(Server $server, string $directory, string $pattern): ?string
    {
        $found = [];
        foreach ($this->files->names($server, $directory) as $name) {
            if (is_string($name) && preg_match($pattern, $name, $m) && MinecraftVersions::looksLikeVersion($m[1])) {
                $found[$name] = $m[1];
            }
        }
        uasort($found, fn ($a, $b) => MinecraftVersions::compare($b, $a));
        foreach ($found as $name => $version) {
            if ($this->fresh($server, $directory, $name)) {
                return $version;
            }
        }

        return null;
    }

    /** Written since the server's last (re)install finished (unknown times count as fresh). */
    private function fresh(Server $server, string $directory, string $name): bool
    {
        if ($server->installed_at === null) {
            return true;
        }
        $modified = $this->files->newest($server, $directory === '' ? '/' : $directory, '/\A' . preg_quote($name, '/') . '\z/');

        return $modified === null || $modified >= $server->installed_at->getTimestamp() - self::INSTALL_SLACK_SECONDS;
    }

    private static function generationKey(Server $server): string
    {
        return 'dacatz:minecraft-version-gen:' . $server->id;
    }
}
