<?php

namespace Pterodactyl\Tests\Integration\Dacatz;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Daemon\ServerFiles;

/**
 * In-memory stand-in for the daemon: files are kept in an array keyed by
 * path ("mods/foo.jar"), and power signals are recorded.
 */
class FakeServerFiles extends ServerFiles
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var string[] */
    public array $signals = [];

    /** @var array<int, array{url: string, path: string}> */
    public array $pulls = [];

    /** @var string[] console commands sent */
    public array $commands = [];

    /** @var array<string, int> path => modified unix time (default: now) */
    public array $modified = [];

    public int $syncs = 0;

    public function list(Server $server, string $directory): array
    {
        return array_map(fn ($name) => ['name' => $name], $this->names($server, $directory));
    }

    public function names(Server $server, string $directory): array
    {
        $prefix = trim($directory, '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';
        $names = [];
        foreach (array_keys($this->files) as $path) {
            if ($prefix === '' || str_starts_with($path, $prefix)) {
                $names[] = explode('/', substr($path, strlen($prefix)))[0];
            }
        }

        return array_values(array_unique($names));
    }

    public function read(Server $server, string $path, int $limit = 4 * 1024 * 1024): ?string
    {
        return $this->files[ltrim($path, '/')] ?? null;
    }

    public function write(Server $server, string $path, string $content): void
    {
        $this->files[ltrim($path, '/')] = $content;
    }

    public function delete(Server $server, string $root, array $names): void
    {
        $root = trim($root, '/');
        foreach ($names as $name) {
            $path = $root === '' ? $name : $root . '/' . $name;
            foreach (array_keys($this->files) as $file) {
                if ($file === $path || str_starts_with($file, $path . '/')) {
                    unset($this->files[$file]);
                }
            }
        }
    }

    public function mkdir(Server $server, string $path): void
    {
    }

    public function mkdirs(Server $server, string $path): void
    {
    }

    public function pull(Server $server, string $url, string $directory, string $filename): void
    {
        $path = trim($directory, '/') === '' ? $filename : trim($directory, '/') . '/' . $filename;
        $this->pulls[] = ['url' => $url, 'path' => $path];
        $this->files[$path] = 'jar:' . $url;
    }

    public function power(Server $server, string $signal): void
    {
        $this->signals[] = $signal;
    }

    public function command(Server $server, array $commands): void
    {
        array_push($this->commands, ...$commands);
    }

    public function sync(Server $server): void
    {
        ++$this->syncs;
    }

    public function newest(Server $server, string $directory, string $pattern): ?int
    {
        $newest = null;
        $prefix = trim($directory, '/') . '/';
        foreach (array_keys($this->files) as $path) {
            if (str_starts_with($path, $prefix) && preg_match($pattern, substr($path, strlen($prefix)))) {
                $time = $this->modified[$path] ?? time();
                $newest = max($newest ?? 0, $time);
            }
        }

        return $newest;
    }
}
