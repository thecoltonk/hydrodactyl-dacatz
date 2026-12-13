<?php

namespace Pterodactyl\Dacatz\Cord;

use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Optimize\ModPicker;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Minecraft\ServerTarget;
use Pterodactyl\Services\Modpacks\ModrinthModpacks;
use Pterodactyl\Services\Modpacks\ModpackException;

/**
 * Puts Simple Discord Link on a server (jar in /mods + rendered config) and
 * takes it off again. Called from CordJob; every daemon call goes through
 * ServerFiles so Wings and Elytra nodes both work.
 */
class CordInstaller
{
    public const MODS = 'mods';

    public function __construct(
        private CordSettings $settings,
        private CordConfig $config,
        private ServerFiles $files,
        private ServerTarget $target,
        private ModrinthModpacks $modrinth,
        private ServerStates $states,
        private ModPicker $picker,
    ) {
    }

    /**
     * Loader + Minecraft version, or a reason Cord can't go on this server.
     *
     * @return array{loader: string, minecraft: string}
     */
    public function target(Server $server): array
    {
        $target = $this->target->detect($server);
        if ($target['kind'] !== 'mod' || $target['loader'] === null) {
            throw new CordException('Cord needs a Fabric, Quilt, Forge or NeoForge server.');
        }
        if ($target['minecraft'] === null) {
            throw new CordException('Could not tell which Minecraft version this server runs. Start it once so the panel can read the version from its log, or set the version in Settings.');
        }

        return ['loader' => $target['loader'], 'minecraft' => $target['minecraft']];
    }

    /**
     * The newest SDLink build on Modrinth for this loader + Minecraft version,
     * preferring the Universal jar and release builds.
     *
     * @return array{version_id: string, url: string, filename: string, dependencies: array}
     */
    public function build(string $loader, string $minecraft): array
    {
        try {
            $versions = $this->modrinth->api('/project/' . rawurlencode($this->settings->project()) . '/version', [
                'loaders' => json_encode([$loader]),
                'game_versions' => json_encode([$minecraft]),
            ]);
        } catch (ModpackException $exception) {
            throw new CordException($exception->getMessage(), 0, $exception);
        }

        $best = null;
        $bestScore = -1;
        foreach (array_values($versions) as $index => $version) {
            if (!is_array($version) || !is_string($version['id'] ?? null)) {
                continue;
            }
            $file = $this->jar($version);
            if ($file === null) {
                continue;
            }
            $label = strtolower(($version['name'] ?? '') . ' ' . ($version['version_number'] ?? '') . ' ' . $file['filename']);
            // Modrinth lists newest first; earlier entries win ties.
            $score = (str_contains($label, 'universal') ? 2 : 0) + (($version['version_type'] ?? 'release') === 'release' ? 1 : 0);
            if ($score > $bestScore) {
                [$best, $bestScore] = [['version_id' => $version['id']] + $file + ['dependencies' => (array) ($version['dependencies'] ?? [])], $score];
            }
        }
        if ($best === null) {
            throw new CordException(sprintf('No Simple Discord Link build for %s %s yet.', ucfirst($loader), $minecraft));
        }

        return $best;
    }

    public function install(Server $server, CordServer $cord): void
    {
        $target = $this->target($server);
        $build = $this->build($target['loader'], $target['minecraft']);

        $this->files->mkdirs($server, self::MODS);
        $present = $this->files->names($server, self::MODS);
        foreach ($present as $name) {
            if ($name !== $cord->jar && $name !== $build['filename'] && self::looksLikeSdlink($name)) {
                throw new CordException(sprintf('/mods already has a Simple Discord Link jar (%s). Remove it first, then turn Cord on.', $name));
            }
        }
        // SDLink needs its library mods (Fabric API, CraterLib, ...) or the
        // loader refuses to start. Add the ones that aren't there; they stay
        // when Cord is turned off, since other mods may come to rely on them.
        $needs = $this->picker->requirements($build['dependencies'], $target['loader'], $target['minecraft'], $present);
        if ($needs['missing'] !== []) {
            throw new CordException(sprintf('Simple Discord Link needs %s, which has no build for %s %s yet.', implode(', ', $needs['missing']), ucfirst($target['loader']), $target['minecraft']));
        }
        if ($cord->jar !== null && $cord->jar !== $build['filename'] && in_array($cord->jar, $present, true)) {
            $this->files->delete($server, '/' . self::MODS, [$cord->jar]);
        }
        foreach ($needs['add'] as $dependency) {
            $this->files->pull($server, $dependency['url'], '/' . self::MODS, $dependency['filename']);
        }
        if ($needs['add'] !== []) {
            Log::info('Cord added Simple Discord Link dependencies', ['server_id' => $server->id, 'jars' => array_column($needs['add'], 'filename')]);
        }
        $this->files->pull($server, $build['url'], '/' . self::MODS, $build['filename']);

        $cord->forceFill([
            'jar' => $build['filename'],
            'loader' => $target['loader'],
            'minecraft' => $target['minecraft'],
            'version_id' => $build['version_id'],
        ])->save();

        $this->writeConfig($server, $cord);
        $this->restartIfRunning($server);
    }

    public function writeConfig(Server $server, CordServer $cord): void
    {
        $this->files->write($server, $this->settings->configPath(), $this->config->render($server, $cord));
    }

    public function uninstall(Server $server, CordServer $cord): void
    {
        if ($cord->jar !== null) {
            $this->files->delete($server, '/' . self::MODS, [$cord->jar]);
        }
        $path = $this->settings->configPath();
        $directory = trim(dirname($path), '/.');
        if (in_array(basename($path), $this->files->names($server, $directory === '' ? '/' : $directory), true)) {
            $this->files->delete($server, $directory === '' ? '/' : '/' . $directory, [basename($path)]);
        }
        $cord->forceFill(['jar' => null, 'version_id' => null])->save();
        $this->restartIfRunning($server);
    }

    public function restartIfRunning(Server $server): void
    {
        try {
            if ($this->states->isActive($server)) {
                $this->files->power($server, 'restart');
            }
        } catch (\Throwable $exception) {
            // The files are in place; the next start picks them up.
            Log::info('Cord could not restart the server', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
        }
    }

    public static function looksLikeSdlink(string $name): bool
    {
        $name = strtolower($name);

        return str_ends_with($name, '.jar') && (str_starts_with($name, 'sdlink') || str_contains($name, 'simple-discord-link') || str_contains($name, 'simplediscordlink'));
    }

    /** @return array{url: string, filename: string}|null */
    private function jar(array $version): ?array
    {
        $files = array_values(array_filter((array) ($version['files'] ?? []), fn ($file) => is_array($file)
            && is_string($file['url'] ?? null) && $this->modrinth->isModrinthCdn($file['url'])
            && is_string($file['filename'] ?? null) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+\-]{0,150}\.jar\z/', $file['filename'])
            && !preg_match('/-(sources|javadoc|dev)\.jar\z/i', $file['filename'])));
        if ($files === []) {
            return null;
        }
        $primary = array_values(array_filter($files, fn ($file) => !empty($file['primary'])))[0] ?? $files[0];

        return ['url' => $primary['url'], 'filename' => $primary['filename']];
    }
}
