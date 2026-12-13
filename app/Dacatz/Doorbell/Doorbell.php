<?php

namespace Pterodactyl\Dacatz\Doorbell;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Facades\Activity;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Dacatz\Plans\PlanLimiter;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Models\DoorbellNode;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Services\Discord\DiscordNotifier;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository as ElytraPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Wake on join. The daemon on each node polls servers(), holds their ports,
 * and calls wake() when a player tries to join. Coverage: only servers that
 * auto-sleep stopped (the "sleeping" flag), with wake on join on.
 */
class Doorbell
{
    /** One wake per server per this long. */
    public const WAKE_COOLDOWN_SECONDS = 120;

    /** More than MAX_ATTEMPTS wake attempts in ATTEMPT_WINDOW minutes with nobody showing up pauses it. */
    public const MAX_ATTEMPTS = 5;
    public const ATTEMPT_WINDOW_MINUTES = 10;
    public const PAUSE_MINUTES = 60;

    /** How long after the last poll that listed a server the daemon may still hold its port. */
    public const HOLD_SECONDS = 300;

    public const WAKING = 'Waking up, rejoin in about a minute';

    public function __construct(
        private ExtensionManager $extensions,
        private DoorbellSettings $settings,
        private PlanLimiter $plans,
        private ServerStates $states,
        private DoorbellRelease $release,
    ) {
    }

    /** Doorbell and auto-sleep both on for this server's owner. */
    public function allowed(Server $server): bool
    {
        return $this->extensions->allowsForServer(Feature::DOORBELL, $server)
            && $this->extensions->allowsForServer(Feature::AUTO_SLEEP, $server);
    }

    /** The server's own choice, else its owner's plan, else the admin default. */
    public function wakeOnJoin(Server $server, ?SleepServer $row): bool
    {
        return $row?->wake_on_join
            ?? $this->plans->planFor($server->user)?->wake_on_join
            ?? $this->settings->defaultOn();
    }

    public function paused(?SleepServer $row): bool
    {
        return $row?->doorbell_paused_until !== null && $row->doorbell_paused_until->isFuture();
    }

    /** Whether the doorbell should hold this server's port right now. */
    public function covers(Server $server, ?SleepServer $row): bool
    {
        return $row !== null && $row->sleeping
            && !$server->isSuspended()
            && $server->allocation !== null
            && $this->allowed($server)
            && $this->wakeOnJoin($server, $row)
            && !$this->paused($row);
    }

    /**
     * Sleeping servers on a node for the daemon to hold.
     *
     * slept_at identifies the sleep: a new value tells the daemon the server
     * fell asleep again, so it can take the port back before its release hold
     * (kept after a wake or panel Start) runs out.
     *
     * @return array<int, array{uuid: string, ip: string, port: int, motd: string, slept_at: int}>
     */
    public function servers(Node $node): array
    {
        if (!$this->extensions->enabled(Feature::DOORBELL) || !$this->extensions->enabled(Feature::AUTO_SLEEP)) {
            return [];
        }
        $rows = SleepServer::query()->where('sleeping', true)
            ->whereHas('server', fn ($q) => $q->where('node_id', $node->id))
            ->with(['server.allocation', 'server.user'])
            ->get();

        $out = [];
        $listed = [];
        foreach ($rows as $row) {
            $server = $row->server;
            if (!$this->covers($server, $row)) {
                continue;
            }
            $out[] = [
                'uuid' => $server->uuid,
                'ip' => (string) $server->allocation->ip,
                'port' => (int) $server->allocation->port,
                'motd' => $this->settings->motd(),
                'slept_at' => (int) $row->slept_at?->getTimestamp(),
            ];
            $listed[] = $row->id;
        }
        if ($listed !== []) {
            SleepServer::query()->whereIn('id', $listed)->update(['doorbell_listed_at' => now()]);
        }

        return $out;
    }

    /**
     * A player tried to join a sleeping server. Start it through the normal
     * start checks; the answer's message is what the player is kicked with.
     *
     * @return array{ok: bool, message: string}
     */
    public function wake(Node $node, string $uuid, string $player): array
    {
        $server = Server::query()->with(['node', 'user', 'allocation'])->where('uuid', $uuid)->where('node_id', $node->id)->first();
        if ($server === null) {
            return $this->no('This server is not on this machine any more.');
        }
        $row = SleepServer::query()->where('server_id', $server->id)->first();

        if ($row !== null && $this->paused($row)) {
            return $this->no('Wake on join is paused for this server. Ask the owner to start it from the panel.');
        }
        if (!$this->covers($server, $row)) {
            if ($this->states->isActive($server)) {
                return ['ok' => true, 'message' => 'Starting up, rejoin in about a minute'];
            }

            return $this->no('This server is offline. Ask the owner to start it from the panel.');
        }

        if ($this->recordAttempt($server, $row, $player)) {
            return $this->no('Too many wake attempts. Wake on join is paused for an hour; ask the owner to start it from the panel.');
        }
        if ($row->last_join_wake_at !== null && $row->last_join_wake_at->gt(now()->subSeconds(self::WAKE_COOLDOWN_SECONDS))) {
            return $this->no('It was woken a moment ago. Give it a minute, then rejoin.');
        }
        if ($this->states->isActive($server)) {
            return ['ok' => true, 'message' => 'Starting up, rejoin in about a minute'];
        }

        // The daemon freed the port before calling us: no need to ask it again.
        $this->release->skip($server);
        try {
            $this->power($server)->setServer($server)->send('start');
        } catch (HttpExceptionInterface $exception) {
            return $this->no($this->short($exception->getMessage()) ?: 'The panel would not start this server.');
        } catch (DaemonConnectionException) {
            return $this->no('The machine this server runs on could not be reached. Try again in a minute.');
        } catch (\Throwable $exception) {
            Log::warning('Doorbell wake failed', ['server_id' => $server->id, 'error' => $exception->getMessage()]);

            return $this->no('Something went wrong waking the server. Try again in a minute.');
        } finally {
            $this->release->skip(null);
        }

        $row->forceFill([
            'sleeping' => false,
            'woke_at' => now(),
            'empty_since' => null,
            'last_join_wake_at' => now(),
        ])->save();
        Activity::actor($server->user)->event('server:sleep.woken')->subject($server)
            ->property(['via' => 'join', 'player' => $player])->log();
        $this->notifyOwner($server, $player);

        return ['ok' => true, 'message' => self::WAKING];
    }

    /** Players showed up: forget the attempts that led here. */
    public function playersSeen(?SleepServer $row): void
    {
        if ($row !== null && !empty($row->join_attempts)) {
            $row->forceFill(['join_attempts' => null])->save();
        }
    }

    /**
     * Note a wake attempt. Returns true when this one tipped the server over
     * the limit (and wake on join is now paused).
     */
    private function recordAttempt(Server $server, SleepServer $row, string $player): bool
    {
        $since = now()->subMinutes(self::ATTEMPT_WINDOW_MINUTES)->getTimestamp();
        $attempts = array_values(array_filter((array) $row->join_attempts, fn ($a) => is_array($a) && ($a['at'] ?? 0) >= $since));
        $attempts[] = ['at' => now()->getTimestamp(), 'player' => $player];

        if (count($attempts) <= self::MAX_ATTEMPTS) {
            $row->forceFill(['join_attempts' => $attempts])->save();

            return false;
        }

        $row->forceFill(['join_attempts' => null, 'doorbell_paused_until' => now()->addMinutes(self::PAUSE_MINUTES)])->save();
        Activity::actor($server->user)->event('server:sleep.doorbell-paused')->subject($server)
            ->property(['attempts' => count($attempts), 'players' => array_values(array_unique(array_column($attempts, 'player')))])->log();

        if (DiscordNotifier::enabled()) {
            DiscordNotifier::send([
                'title' => 'Wake on join paused',
                'color' => DiscordNotifier::AMBER,
                'description' => sprintf(
                    '**%s** had %d wake attempts in %d minutes from players who never stayed (%s). Wake on join is paused for an hour.',
                    DiscordNotifier::escape($server->name),
                    count($attempts),
                    self::ATTEMPT_WINDOW_MINUTES,
                    DiscordNotifier::escape(implode(', ', array_unique(array_column($attempts, 'player'))), 200),
                ),
            ], null, false, true);
        }

        return true;
    }

    private function notifyOwner(Server $server, string $player): void
    {
        if (!$this->settings->notifyOwner() || !DiscordNotifier::enabled() || !$server->user?->discord_id) {
            return;
        }
        DiscordNotifier::send([
            'title' => 'Server woke up',
            'color' => DiscordNotifier::GREEN,
            'description' => sprintf('**%s** woke up because **%s** joined.', DiscordNotifier::escape($server->name), DiscordNotifier::escape($player, 16)),
        ], $server->user, false, false);
    }

    private function power(Server $server): WingsPower|ElytraPower
    {
        return strtolower((string) $server->node->daemonType) === 'wings' ? app(WingsPower::class) : app(ElytraPower::class);
    }

    /** Kick messages are one short line. */
    private function short(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', strip_tags($message)) ?? '');

        return mb_strlen($message) > 200 ? mb_substr($message, 0, 197) . '...' : $message;
    }

    /** @return array{ok: false, message: string} */
    private function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
