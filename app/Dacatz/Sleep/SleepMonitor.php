<?php

namespace Pterodactyl\Dacatz\Sleep;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Facades\Activity;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Pterodactyl\Dacatz\Daemon\ServerFiles;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Services\Discord\DiscordNotifier;

/**
 * Every minute: count players on each server that auto-sleeps, and stop the
 * ones that have been empty long enough. A stopped (sleeping) server no longer
 * counts against a concurrent plan, so its RAM/CPU is free for another.
 */
class SleepMonitor
{
    /** Servers that only just started get this long before they're checked. */
    public const GRACE_MS = 120_000;

    public function __construct(
        private SleepPolicy $policy,
        private SleepSettings $settings,
        private PlayerCounter $players,
        private ServerStates $states,
        private ServerFiles $files,
    ) {
    }

    public function run(): void
    {
        $rows = SleepServer::query()->get()->keyBy('server_id');
        $planUsers = UserPlan::query()->where('sleep_minutes', '>', 0)->pluck('user_id');
        $servers = Server::query()->with(['node', 'egg', 'allocation', 'user'])
            ->where(function ($query) use ($planUsers, $rows) {
                $query->whereIn('owner_id', $planUsers)
                    ->orWhereIn('id', $rows->filter(fn (SleepServer $row) => $row->enabled === true || $row->sleeping)->keys());
            })
            ->get();

        foreach ($servers as $server) {
            try {
                $this->check($server, $rows->get($server->id));
            } catch (\Throwable $exception) {
                Log::info('Auto-sleep check failed', ['server_id' => $server->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    public function check(Server $server, ?SleepServer $row): void
    {
        $node = $server->node;
        $entry = $node === null ? null : ($this->states->forNode($node)[$server->uuid] ?? null);
        if ($entry === null) {
            return; // daemon unreachable
        }
        $running = $entry['state'] === 'running';

        // Started again (panel, websocket, schedule...): it's awake.
        if ($row?->sleeping && in_array($entry['state'], ServerStates::ACTIVE, true)) {
            $row->forceFill(['sleeping' => false, 'woke_at' => now(), 'empty_since' => null])->save();
        }

        $policy = $this->policy->effective($server, $row);
        if (!$policy['enabled'] || !$running || $server->isSuspended() || !$this->players->supports($server)) {
            $this->clear($row);

            return;
        }
        if ($entry['uptime'] < self::GRACE_MS) {
            return;
        }

        $online = $this->players->online($server);
        if ($online > 0 && !empty($row?->join_attempts)) {
            // Whoever rang the doorbell showed up: those attempts weren't abuse.
            $row->forceFill(['join_attempts' => null])->save();
        }
        if ($online === null || $online > 0) {
            // Busy, or we can't tell: never put a server to sleep on a guess.
            $this->clear($row);

            return;
        }

        $row ??= SleepServer::query()->firstOrNew(['server_id' => $server->id]);
        if ($row->empty_since === null) {
            $row->forceFill(['empty_since' => now()])->save();

            return;
        }
        if ($row->empty_since->gt(now()->subMinutes($policy['minutes']))) {
            return;
        }

        $this->sleep($server, $row, $policy['minutes']);
    }

    public function sleep(Server $server, SleepServer $row, int $minutes): void
    {
        $this->files->power($server, 'stop');
        $row->forceFill(['sleeping' => true, 'slept_at' => now(), 'empty_since' => null])->save();

        Activity::event('server:sleep.slept')->subject($server)->property(['minutes' => $minutes])->log();
        $this->notify($server, $minutes);
    }

    public static function wakeUrl(Server $server): string
    {
        return URL::temporarySignedRoute('dacatz.wake', now()->addDays(7), ['server' => $server->uuid]);
    }

    private function notify(Server $server, int $minutes): void
    {
        if (!DiscordNotifier::enabled() || (!$this->settings->notifyOwner() && !$this->settings->notifyFeed())) {
            return;
        }
        DiscordNotifier::send([
            'title' => 'Server is asleep',
            'color' => DiscordNotifier::GRAY,
            'description' => sprintf(
                '**%s** had nobody online for %d minutes, so the panel stopped it to free up resources. Wake it with the button or the Start button in the panel.',
                DiscordNotifier::escape($server->name),
                $minutes,
            ),
        ], $this->settings->notifyOwner() ? $server->user : null, false, $this->settings->notifyFeed(), ['Wake it', self::wakeUrl($server)]);
    }

    private function clear(?SleepServer $row): void
    {
        if ($row?->empty_since !== null) {
            $row->forceFill(['empty_since' => null])->save();
        }
    }
}
