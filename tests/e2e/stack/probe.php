<?php

/*
| Reads and nudges panel state for the in-game tests, where the client API
| has nothing to offer (e.g. pretend auto-sleep stopped a server). Run inside
| the panel container:
|   php tests/e2e/stack/probe.php <action> [json args]
| Prints one JSON object.
*/

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Cord\CordSettings;
use Pterodactyl\Dacatz\Sleep\SleepSettings;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Minecraft\ServerTarget;
use Pterodactyl\Dacatz\BoxGuard\BoxGuardSettings;

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$action = $argv[1] ?? '';
$args = json_decode($argv[2] ?? '{}', true) ?: [];
$server = isset($args['server']) ? Server::query()->findOrFail((int) $args['server']) : null;

$row = fn (?object $model) => $model?->toArray();

$out = match ($action) {
    // What the panel thinks the server runs (version detection).
    'target' => (function () use ($server) {
        $target = app(ServerTarget::class);
        $out = $target->detect($server);
        if (method_exists($target, 'version')) {
            $out['detail'] = $target->version($server);
        }

        return $out;
    })(),

    'optimize' => $row(OptimizeServer::query()->where('server_id', $server->id)->first()),
    'optimize-reset' => ['deleted' => OptimizeServer::query()->where('server_id', $server->id)->delete()],

    'sleep' => $row(SleepServer::query()->where('server_id', $server->id)->first()),
    'sleep-reset' => ['deleted' => SleepServer::query()->where('server_id', $server->id)->delete()],
    'sleep-settings' => (function () use ($args) {
        app(SleepSettings::class)->save($args);

        return ['min_minutes' => app(SleepSettings::class)->minMinutes()];
    })(),
    // Pretend auto-sleep stopped it (the server must already be offline).
    'mark-sleeping' => (function () use ($server) {
        $sleep = SleepServer::query()->firstOrNew(['server_id' => $server->id]);
        $sleep->forceFill(['sleeping' => true, 'slept_at' => now(), 'empty_since' => null])->save();

        return $sleep->toArray();
    })(),
    // Forget wake attempts / cooldown / pause between doorbell checks.
    'doorbell-reset' => (function () use ($server) {
        SleepServer::query()->where('server_id', $server->id)
            ->update(['last_join_wake_at' => null, 'join_attempts' => null, 'doorbell_paused_until' => null]);

        return ['ok' => true];
    })(),

    'box' => (function () use ($args) {
        app(BoxGuardSettings::class)->save($args);

        return ['ok' => true];
    })(),

    'cord' => $row(CordServer::query()->where('server_id', $server->id)->first()),
    'cord-settings' => (function () use ($args) {
        app(CordSettings::class)->save($args);

        return ['configured' => app(CordSettings::class)->hasToken()];
    })(),

    'variable' => (function () use ($server, $args) {
        $variable = $server->variables()->where('env_variable', $args['name'])->first();
        if (array_key_exists('value', $args)) {
            \Pterodactyl\Models\ServerVariable::query()->updateOrCreate(['server_id' => $server->id, 'variable_id' => $variable->id], ['variable_value' => $args['value']]);
            $variable = $server->variables()->where('env_variable', $args['name'])->first();
        }

        return ['value' => $variable?->server_value];
    })(),

    default => ['error' => "unknown action $action"],
};

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
