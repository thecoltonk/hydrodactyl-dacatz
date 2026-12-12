<?php

namespace Pterodactyl\Dacatz\Sleep;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Whether a server auto-sleeps and after how long: the server's own choice if
 * it made one, else its owner's plan, else off.
 */
class SleepPolicy
{
    public function __construct(
        private SleepSettings $settings,
        private PlanLimiter $plans,
        private ExtensionManager $extensions,
    ) {
    }

    /**
     * @return array{allowed: bool, enabled: bool, minutes: int, source: 'server'|'plan'|'off', plan_minutes: int|null}
     */
    public function effective(Server $server, ?SleepServer $row = null): array
    {
        $allowed = $this->extensions->allowsForServer(Feature::AUTO_SLEEP, $server);
        $planMinutes = $allowed ? ($this->plans->planFor($server->user)?->sleep_minutes ?: null) : null;
        $row ??= SleepServer::query()->where('server_id', $server->id)->first();

        $enabled = $allowed && ($row?->enabled ?? ($planMinutes !== null));
        $minutes = $row?->minutes ?? $planMinutes ?? $this->settings->defaultMinutes();

        return [
            'allowed' => $allowed,
            'enabled' => $enabled,
            'minutes' => max($this->settings->minMinutes(), min(SleepSettings::MAX_MINUTES, $minutes)),
            'source' => !$enabled ? 'off' : ($row?->enabled !== null ? 'server' : 'plan'),
            'plan_minutes' => $planMinutes,
        ];
    }
}
