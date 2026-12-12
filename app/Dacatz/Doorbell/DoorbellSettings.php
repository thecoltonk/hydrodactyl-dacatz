<?php

namespace Pterodactyl\Dacatz\Doorbell;

use Pterodactyl\Models\Setting;
use Illuminate\Database\QueryException;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/** Wake-on-join admin settings (settings::dacatz:doorbell:*). */
class DoorbellSettings
{
    public const PREFIX = 'settings::dacatz:doorbell:';

    public const DEFAULT_MOTD = '💤 Sleeping, join to wake';

    public const MAX_MOTD = 120;

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    /** What the server list shows for a sleeping server. */
    public function motd(): string
    {
        $value = trim((string) $this->raw('motd'));

        return $value === '' ? self::DEFAULT_MOTD : $value;
    }

    /** Wake on join for auto-slept servers when neither the server nor its plan says. */
    public function defaultOn(): bool
    {
        return $this->raw('default_on') !== 'false';
    }

    /** DM the owner (Wisard) "Server woke up because Player joined." */
    public function notifyOwner(): bool
    {
        return $this->raw('notify_owner') === 'true';
    }

    /** Port the daemon's local API listens on (used in the install command). */
    public function apiPort(): int
    {
        $value = (int) $this->raw('api_port');

        return $value >= 1 && $value <= 65535 ? $value : 8091;
    }

    public function save(array $values): void
    {
        if (array_key_exists('motd', $values)) {
            $this->settings->set(self::PREFIX . 'motd', mb_substr(trim((string) $values['motd']), 0, self::MAX_MOTD));
        }
        if (array_key_exists('api_port', $values)) {
            $this->settings->set(self::PREFIX . 'api_port', (string) (int) $values['api_port']);
        }
        foreach (['default_on', 'notify_owner'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $this->settings->set(self::PREFIX . $flag, $values[$flag] ? 'true' : 'false');
            }
        }
        $this->cache = null;
    }

    private function raw(string $key): ?string
    {
        if ($this->cache === null) {
            $this->cache = [];
            try {
                foreach (Setting::query()->where('key', 'like', self::PREFIX . '%')->get() as $row) {
                    $this->cache[substr($row->key, strlen(self::PREFIX))] = (string) $row->value;
                }
            } catch (QueryException) {
            }
        }

        return $this->cache[$key] ?? null;
    }
}
