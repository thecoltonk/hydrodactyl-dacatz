<?php

namespace Pterodactyl\Dacatz\Http\Controllers;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Dacatz\Daemon\ServerStates;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository as WingsPower;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository as ElytraPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The "Wake it" link Wisard sends when a server falls asleep. The link is
 * signed and expires after a week; it can only start that one server, and the
 * start goes through the same plan/box checks as the Start button.
 */
class WakeController extends Controller
{
    public function show(Request $request, string $server): View
    {
        $model = $this->server($server);

        return view('dacatz::wake', ['server' => $model, 'result' => null, 'error' => null, 'action' => $request->fullUrl()]);
    }

    public function wake(Request $request, string $server, ServerStates $states): View
    {
        $model = $this->server($server);
        $error = null;
        $result = null;

        if ($states->isActive($model)) {
            $result = 'It is already awake.';
        } else {
            $repository = strtolower((string) $model->node->daemonType) === 'wings' ? app(WingsPower::class) : app(ElytraPower::class);
            try {
                $repository->setServer($model)->send('start');
                SleepServer::query()->where('server_id', $model->id)->update(['sleeping' => false, 'woke_at' => now(), 'empty_since' => null]);
                Activity::actor($model->user)->event('server:sleep.woken')->subject($model)->property(['via' => 'discord'])->log();
                $result = 'Waking up. It will be ready in a minute or two.';
            } catch (HttpExceptionInterface $exception) {
                $error = $exception->getMessage();
            } catch (DaemonConnectionException) {
                $error = 'The machine this server runs on could not be reached. Try again in a minute.';
            }
        }

        return view('dacatz::wake', ['server' => $model, 'result' => $result, 'error' => $error, 'action' => $request->fullUrl()]);
    }

    private function server(string $uuid): Server
    {
        return Server::query()->with('node', 'user')->where('uuid', $uuid)->firstOrFail();
    }
}
