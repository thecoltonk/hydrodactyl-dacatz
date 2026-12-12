<?php

namespace Pterodactyl\Dacatz\Sleep;

use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/** Auto-sleep admin settings (settings::dacatz:sleep:*). */
class SleepSettings
{
    public const PREFIX = 'settings::dacatz:sleep:';

    public const MAX_MINUTES = 10080; // a week

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    /** Minutes used when a server opts in without picking its own and its plan has none. */
    public function defaultMinutes(): int
    {
        return $this->int('default_minutes', 30);
    }

    /** Owners can't pick less than this (stops servers flapping on a short idle). */
    public function minMinutes(): int
    {
        return $this->int('min_minutes', 5);
    }

    /** DM the owner (via Wisard) when a server falls asleep, with a wake link. */
    public function notifyOwner(): bool
    {
        return $this->raw('notify_owner') !== 'false';
    }

    /** Also post it to the staff feed channel. */
    public function notifyFeed(): bool
    {
        return $this->raw('notify_feed') === 'true';
    }

    public function save(array $values): void
    {
        foreach (['default_minutes', 'min_minutes'] as $key) {
            if (array_key_exists($key, $values)) {
                $this->settings->set(self::PREFIX . $key, (string) (int) $values[$key]);
            }
        }
        foreach (['notify_owner', 'notify_feed'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $this->settings->set(self::PREFIX . $flag, $values[$flag] ? 'true' : 'false');
            }
        }
        $this->cache = null;
    }

    private function int(string $key, int $default): int
    {
        $value = $this->raw($key);

        return $value === null || !is_numeric($value) ? $default : max(1, min(self::MAX_MINUTES, (int) $value));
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
