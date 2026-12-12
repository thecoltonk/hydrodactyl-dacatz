<?php

namespace Pterodactyl\Dacatz\Cord;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Cord admin settings, kept in the panel's settings table under
 * settings::dacatz:cord:*. The bot token is stored encrypted with the panel's
 * APP_KEY and never sent back to the browser.
 */
class CordSettings
{
    public const PREFIX = 'settings::dacatz:cord:';

    public const DEFAULT_SERVER_NAME = 'Da Catz';
    public const DEFAULT_PROJECT = 'sdlink';
    public const DEFAULT_CONFIG_PATH = 'config/simple-discord-link.toml';

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private SettingsRepositoryInterface $settings, private Encrypter $encrypter)
    {
    }

    public function hasToken(): bool
    {
        return $this->token() !== null;
    }

    public function token(): ?string
    {
        $raw = (string) $this->raw('bot_token');
        if ($raw === '') {
            return null;
        }
        try {
            $token = trim((string) $this->encrypter->decrypt($raw));
        } catch (DecryptException) {
            return null;
        }

        return $token === '' ? null : $token;
    }

    public function channelId(): string
    {
        return (string) $this->raw('channel_id');
    }

    public function serverName(): string
    {
        $name = trim((string) $this->raw('server_name'));

        return $name === '' ? self::DEFAULT_SERVER_NAME : $name;
    }

    /** The one server that posts status and channel-topic updates for the bot. */
    public function primaryServerId(): ?int
    {
        $id = (int) $this->raw('primary_server_id');

        return $id > 0 ? $id : null;
    }

    /** Put each server's name in its start/stop messages instead of "Server" (off by default). */
    public function nameInStartStop(): bool
    {
        return $this->raw('name_in_start_stop') === 'true';
    }

    /** Modrinth project (slug or id) of Simple Discord Link. */
    public function project(): string
    {
        $project = trim((string) $this->raw('project'));

        return preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $project) ? $project : self::DEFAULT_PROJECT;
    }

    /** Where SDLink reads its config, relative to the server root. */
    public function configPath(): string
    {
        $path = trim((string) $this->raw('config_path'));

        return self::safeRelativePath($path) && str_ends_with($path, '.toml') ? $path : self::DEFAULT_CONFIG_PATH;
    }

    public static function safeRelativePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 191 || str_starts_with($path, '/') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1f\x7f:]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $values bot_token (only when changed; '' keeps
     *                                     it), clear_token, channel_id, server_name, primary_server_id,
     *                                     name_in_start_stop, project, config_path
     */
    public function save(array $values): void
    {
        if (!empty($values['clear_token'])) {
            $this->settings->set(self::PREFIX . 'bot_token', '');
        } elseif (trim((string) ($values['bot_token'] ?? '')) !== '') {
            $this->settings->set(self::PREFIX . 'bot_token', $this->encrypter->encrypt(trim((string) $values['bot_token'])));
        }
        foreach (['channel_id', 'server_name', 'project', 'config_path'] as $key) {
            if (array_key_exists($key, $values)) {
                $this->settings->set(self::PREFIX . $key, trim((string) $values[$key]));
            }
        }
        if (array_key_exists('primary_server_id', $values)) {
            $this->settings->set(self::PREFIX . 'primary_server_id', (string) (int) $values['primary_server_id']);
        }
        if (array_key_exists('name_in_start_stop', $values)) {
            $this->settings->set(self::PREFIX . 'name_in_start_stop', $values['name_in_start_stop'] ? 'true' : 'false');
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
