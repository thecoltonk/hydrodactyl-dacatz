<?php

namespace Pterodactyl\Dacatz\Power;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Daemon\ServerStates;

/**
 * Everything that must say yes before a server starts. Called by the guarded
 * power repositories, so HTTP power actions, schedules, modpack restarts and
 * artisan bulk actions all go through it.
 */
class StartGuard
{
    /** @var array<int, callable(Server): void> extra checks registered by other features */
    private array $checks = [];

    public function __construct(private PlanLimiter $plans, private ServerStates $states)
    {
    }

    /** @var array<int, callable(Server, string): void> told about every signal the panel sent */
    private array $listeners = [];

    public function extend(callable $check): void
    {
        $this->checks[] = $check;
    }

    /** Be told (after the fact) about every power signal sent through the panel. */
    public function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException when the start isn't allowed
     */
    public function beforeSignal(Server $server, string $signal): void
    {
        $signal = strtolower(trim($signal));
        if ($signal === 'stop' || $signal === 'kill') {
            $this->states->forgetStarted($server);

            return;
        }
        if ($signal !== 'start' && $signal !== 'restart') {
            return;
        }
        // Decide on fresh states: a server that stopped seconds ago may still be
        // "stopping" in the short-lived cache and would count as running.
        $this->states->fresh();
        // A restart of a running server doesn't add anything.
        if ($this->states->isActive($server)) {
            return;
        }

        $this->plans->assertStart($server);
        foreach ($this->checks as $check) {
            $check($server);
        }
    }

    public function afterSignal(Server $server, string $signal): void
    {
        $signal = strtolower(trim($signal));
        if ($signal === 'start' || $signal === 'restart') {
            $this->states->markStarted($server);
        }
        foreach ($this->listeners as $listener) {
            try {
                $listener($server, $signal);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Websocket token permissions for this server: when starts are guarded,
     * start/restart are left out so the console has to use the panel's power
     * endpoint (which runs the checks). "*" is expanded so it can be trimmed.
     *
     * @param string[] $permissions
     *
     * @return string[]
     */
    public function websocketPermissions(Server $server, array $permissions): array
    {
        if (!$this->guards($server)) {
            return $permissions;
        }
        if (in_array('*', $permissions, true)) {
            $expanded = [];
            foreach (\Pterodactyl\Models\Permission::permissions() as $group => $info) {
                foreach (array_keys($info['keys']) as $key) {
                    $expanded[] = "$group.$key";
                }
            }
            $permissions = array_merge($expanded, array_values(array_filter($permissions, fn ($p) => $p !== '*')));
        }

        return array_values(array_diff($permissions, ['control.start', 'control.restart']));
    }

    /**
     * Whether start/restart must go through the panel for this server (so the
     * websocket token leaves those permissions out).
     */
    public function guards(Server $server): bool
    {
        if ($this->plans->planFor($server->user) !== null) {
            return true;
        }
        foreach ($this->checks as $check) {
            if ($check instanceof GuardsStarts && $check->guards($server)) {
                return true;
            }
        }

        return false;
    }
}
