<?php

namespace Pterodactyl\Dacatz\Optimize;

use Pterodactyl\Services\Modpacks\ModrinthModpacks;
use Pterodactyl\Services\Modpacks\ModpackException;

/**
 * Chooses which curated performance mods to add to a server: a Modrinth build
 * for the loader + Minecraft version, not already in the pack, server-side,
 * and not marked incompatible with (or needing something missing from) what's
 * installed.
 */
class ModPicker
{
    public function __construct(private ModrinthModpacks $modrinth)
    {
    }

    /**
     * @param array<int, array{slug: string, name: string, skip_if: string[]}> $entries
     * @param string[] $installed jar file names already in the folder
     *
     * @return array{add: array<int, array{slug: string, title: string, version_id: string, url: string, filename: string}>, skipped: array<int, array{slug: string, title: string, reason: string}>}
     */
    public function pick(array $entries, string $loader, string $minecraft, array $installed): array
    {
        $installed = array_values(array_filter($installed, fn ($name) => str_ends_with(strtolower($name), '.jar')));
        $add = [];
        $skipped = [];
        $projects = $this->projects(array_column($entries, 'slug'));

        foreach ($entries as $entry) {
            $project = $projects[strtolower($entry['slug'])] ?? null;
            $title = (string) ($project['title'] ?? $entry['name']);
            $skip = function (string $reason) use (&$skipped, $entry, $title): void {
                $skipped[] = ['slug' => $entry['slug'], 'title' => $title, 'reason' => $reason];
            };

            if ($this->present([$entry['slug'], $entry['name'], $title], $installed)) {
                $skip('already in the pack');
                continue;
            }
            foreach ($entry['skip_if'] as $other) {
                if ($this->present([$other], $installed) || in_array($other, array_column($add, 'slug'), true)) {
                    $skip(sprintf('%s is already there', $other));
                    continue 2;
                }
            }
            if ($project === null) {
                $skip('not found on Modrinth');
                continue;
            }
            if (($project['server_side'] ?? null) === 'unsupported') {
                $skip('client-side only');
                continue;
            }

            $version = $this->version($entry['slug'], $loader, $minecraft);
            if ($version === null) {
                $skip(sprintf('no build for %s %s', ucfirst($loader), $minecraft));
                continue;
            }
            $file = $this->jar($version);
            if ($file === null) {
                $skip('no downloadable jar on Modrinth');
                continue;
            }

            $dependencies = array_values(array_filter((array) ($version['dependencies'] ?? []), 'is_array'));
            $related = $this->projects(array_values(array_unique(array_filter(array_column($dependencies, 'project_id'), 'is_string'))));
            foreach ($dependencies as $dependency) {
                $other = $related[strtolower((string) ($dependency['project_id'] ?? ''))] ?? null;
                if ($other === null) {
                    continue;
                }
                $names = [(string) ($other['slug'] ?? ''), (string) ($other['title'] ?? '')];
                $there = $this->present($names, $installed) || array_intersect(array_map('strtolower', $names), array_map('strtolower', array_column($add, 'slug'))) !== [];
                $type = $dependency['dependency_type'] ?? null;
                if ($type === 'incompatible' && $there) {
                    $skip(sprintf('incompatible with %s', $other['title'] ?? $other['slug']));
                    continue 2;
                }
                if ($type === 'required' && !$there) {
                    $skip(sprintf('needs %s, which isn\'t installed', $other['title'] ?? $other['slug']));
                    continue 2;
                }
            }

            $add[] = ['slug' => $entry['slug'], 'title' => $title, 'version_id' => (string) $version['id']] + $file;
        }

        return ['add' => $add, 'skipped' => $skipped];
    }

    /**
     * A single build of a project for a loader + version (plugins included).
     *
     * @return array{version_id: string, url: string, filename: string}|null
     */
    public function build(string $slug, array $loaders, string $minecraft): ?array
    {
        $version = $this->version($slug, $loaders, $minecraft);
        $file = $version === null ? null : $this->jar($version);

        return $file === null ? null : ['version_id' => (string) $version['id']] + $file;
    }

    /**
     * Builds of a version's required dependencies (and theirs) that aren't
     * installed yet. `missing` names any that have no build for this loader +
     * Minecraft version.
     *
     * @param array $dependencies a Modrinth version's `dependencies`
     * @param string[] $installed jar file names already in the folder
     *
     * @return array{add: array<int, array{slug: string, title: string, version_id: string, url: string, filename: string}>, missing: string[]}
     */
    public function requirements(array $dependencies, string $loader, string $minecraft, array $installed): array
    {
        $installed = array_values(array_filter($installed, fn ($name) => str_ends_with(strtolower($name), '.jar')));
        $add = [];
        $missing = [];
        $seen = [];
        $queue = [$dependencies];
        while ($queue !== [] && count($seen) < 16) {
            $ids = [];
            foreach ((array) array_shift($queue) as $dependency) {
                $id = is_array($dependency) && ($dependency['dependency_type'] ?? null) === 'required' ? ($dependency['project_id'] ?? null) : null;
                if (is_string($id) && !isset($seen[strtolower($id)])) {
                    $seen[strtolower($id)] = true;
                    $ids[] = $id;
                }
            }
            $projects = $this->projects($ids);
            foreach ($ids as $id) {
                $project = $projects[strtolower($id)] ?? null;
                if ($project === null || !is_string($project['slug'] ?? null)) {
                    $missing[] = $id;
                    continue;
                }
                $title = (string) ($project['title'] ?? $project['slug']);
                if ($this->present([$project['slug'], $title], array_merge($installed, array_column($add, 'filename')))) {
                    continue;
                }
                $version = $this->version($project['slug'], $loader, $minecraft);
                $file = $version === null ? null : $this->jar($version);
                if ($file === null) {
                    $missing[] = $title;
                    continue;
                }
                $add[] = ['slug' => $project['slug'], 'title' => $title, 'version_id' => (string) $version['id']] + $file;
                $queue[] = (array) ($version['dependencies'] ?? []);
            }
        }

        return ['add' => $add, 'missing' => $missing];
    }

    /** Whether any installed jar's name contains one of these names (letters and digits only). */
    public function present(array $names, array $installed): bool
    {
        $needles = array_values(array_filter(array_map([self::class, 'normalize'], $names), fn ($n) => strlen($n) >= 4));
        foreach ($installed as $file) {
            $haystack = self::normalize(preg_replace('/\.jar\z/i', '', $file));
            foreach ($needles as $needle) {
                if (str_contains($haystack, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function normalize(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }

    /** @return array<string, array> keyed by lower-case slug and id */
    private function projects(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($id) => is_string($id) && preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $id)));
        if ($ids === []) {
            return [];
        }
        try {
            $rows = $this->modrinth->api('/projects', ['ids' => json_encode($ids)]);
        } catch (ModpackException) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $map[strtolower($row['id'])] = $row;
                if (is_string($row['slug'] ?? null)) {
                    $map[strtolower($row['slug'])] = $row;
                }
            }
        }

        return $map;
    }

    private function version(string $slug, string|array $loader, string $minecraft): ?array
    {
        $loaders = is_array($loader) ? $loader : ($loader === 'quilt' ? ['quilt', 'fabric'] : [$loader]);
        try {
            $versions = $this->modrinth->api('/project/' . rawurlencode($slug) . '/version', [
                'loaders' => json_encode($loaders),
                'game_versions' => json_encode([$minecraft]),
            ]);
        } catch (ModpackException) {
            return null;
        }
        $fallback = null;
        foreach ($versions as $version) {
            if (!is_array($version) || !is_string($version['id'] ?? null) || $this->jar($version) === null) {
                continue;
            }
            $type = $version['version_type'] ?? 'release';
            if ($type === 'release') {
                return $version;
            }
            if ($type === 'beta' && $fallback === null) {
                $fallback = $version;
            }
        }

        return $fallback;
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
