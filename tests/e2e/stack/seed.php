<?php

/*
| Seeds the e2e staging panel. Run inside the panel container:
|   php tests/e2e/stack/seed.php base      users, plans, node, allocations, eggs, extensions
|   php tests/e2e/stack/seed.php servers   the test servers (needs Wings up)
| Writes tests/e2e/.runtime/seed.json for the tests. Idempotent.
*/

use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\UserPlan;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Pterodactyl\Services\Users\UserCreationService;
use Pterodactyl\Services\Servers\ServerCreationService;

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$phase = $argv[1] ?? 'base';
$out = __DIR__ . '/../.runtime/seed.json';
$seed = is_file($out) ? json_decode(file_get_contents($out), true) : [];

const PASSWORD = 'e2e-password-1';
// Wings rewrites loopback allocations to its bridge IP, so use that IP directly:
// the doorbell then binds the same address Docker publishes on.
const E2E_IP = '172.30.0.1';

function user(string $username, bool $admin): User
{
    $user = User::query()->where('username', $username)->first();
    if ($user) {
        return $user;
    }

    return app(UserCreationService::class)->handle([
        'email' => "$username@e2e.test",
        'username' => $username,
        'name_first' => ucfirst($username),
        'name_last' => 'E2e',
        'password' => PASSWORD,
        'root_admin' => $admin,
    ]);
}

if ($phase === 'base') {
    if (!Egg::query()->exists()) {
        Artisan::call('db:seed', ['--force' => true]);
    }
    $admin = user('admin', true);
    $player = user('player', false);
    $packer = user('packer', false);

    // Allocated plan: room for a few servers. Concurrent plan: what's running must fit 2.5 GB.
    UserPlan::query()->updateOrCreate(['user_id' => $player->id], [
        'memory' => 6144, 'cpu' => 400, 'disk' => 20480, 'servers' => 3, 'limit_mode' => UserPlan::MODE_ALLOCATED,
    ]);
    UserPlan::query()->updateOrCreate(['user_id' => $packer->id], [
        'memory' => 2560, 'cpu' => 200, 'disk' => 20480, 'servers' => 0, 'limit_mode' => UserPlan::MODE_CONCURRENT,
    ]);

    $location = Location::query()->firstOrCreate(['short' => 'e2e'], ['long' => 'e2e staging']);
    $node = Node::query()->where('name', 'e2e-node')->first() ?? app(NodeCreationService::class)->handle([
        'name' => 'e2e-node',
        'location_id' => $location->id,
        'public' => true,
        'fqdn' => '127.0.0.1',
        'internal_fqdn' => 'host.docker.internal',
        'scheme' => 'http',
        'behind_proxy' => false,
        'memory' => 12288,
        'memory_overallocate' => 0,
        'disk' => 30720,
        'disk_overallocate' => 0,
        'upload_size' => 100,
        'daemonListen' => 8443,
        'daemonSFTP' => 2022,
        'daemonBase' => getenv('E2E_WINGS_ROOT') ? getenv('E2E_WINGS_ROOT') . '/volumes' : '/var/lib/pterodactyl/volumes',
        'backupDisk' => 'local',
        'maintenance_mode' => false,
    ]);
    foreach (range(25565, 25570) as $port) {
        Allocation::query()->firstOrCreate(['node_id' => $node->id, 'ip' => E2E_IP, 'port' => $port]);
    }

    $extensions = app(ExtensionManager::class);
    foreach (Feature::keys() as $key) {
        $extensions->save($key, true, 'everyone', []);
    }

    $seed['password'] = PASSWORD;
    $seed['ip'] = E2E_IP;
    $seed['users'] = ['admin' => $admin->id, 'player' => $player->id, 'packer' => $packer->id];
    $seed['node'] = ['id' => $node->id, 'uuid' => $node->uuid];
    // Wings config, with paths rewritten by run.sh.
    file_put_contents(__DIR__ . '/../.runtime/wings-config.json', json_encode($node->getConfiguration(), JSON_PRETTY_PRINT));
}

if ($phase === 'keys') {
    // Client API keys for the game tests (plain text only in .runtime/seed.json).
    foreach (['admin', 'player', 'packer'] as $username) {
        $user = User::query()->where('username', $username)->firstOrFail();
        \Pterodactyl\Models\ApiKey::query()->where('user_id', $user->id)->where('memo', 'e2e')->delete();
        $key = app(\Pterodactyl\Services\Api\KeyCreationService::class)
            ->setKeyType(\Pterodactyl\Models\ApiKey::TYPE_ACCOUNT)
            ->handle(['user_id' => $user->id, 'memo' => 'e2e', 'allowed_ips' => []]);
        $seed['keys'][$username] = $key->identifier . decrypt($key->token);
    }
    // Doorbell daemon token for the node.
    $node = Node::query()->where('name', 'e2e-node')->firstOrFail();
    $seed['doorbell_token'] = \Pterodactyl\Dacatz\Models\DoorbellNode::reset($node);
}

if ($phase === 'servers') {
    $node = Node::query()->where('name', 'e2e-node')->firstOrFail();
    $eggs = [
        'fabric' => Egg::query()->where('name', 'Fabric')->firstOrFail(),
        'paper' => Egg::query()->where('name', 'Paper')->firstOrFail(),
    ];
    $servers = [
        // name => [owner, egg, port, image]
        'fabric' => ['player', 'fabric', 25565, 'ghcr.io/pterodactyl/yolks:java_21'],
        'paper' => ['packer', 'paper', 25566, 'ghcr.io/pterodactyl/yolks:java_21'],
        'paper-spare' => ['packer', 'paper', 25567, 'ghcr.io/pterodactyl/yolks:java_21'],
    ];
    foreach ($servers as $name => [$owner, $eggKey, $port, $image]) {
        $existing = Server::query()->where('name', "e2e-$name")->first();
        if (!$existing) {
            $egg = $eggs[$eggKey];
            $allocation = Allocation::query()->where('node_id', $node->id)->where('port', $port)->firstOrFail();
            $environment = [];
            foreach ($egg->variables as $variable) {
                $environment[$variable->env_variable] = $variable->default_value;
            }
            // The panel only knows "latest"; the files say 1.21.11 (like prod).
            $environment['MINECRAFT_VERSION'] = 'latest';
            $existing = app(ServerCreationService::class)->handle([
                'name' => "e2e-$name",
                'owner_id' => User::query()->where('username', $owner)->value('id'),
                'egg_id' => $egg->id,
                'nest_id' => $egg->nest_id,
                'allocation_id' => $allocation->id,
                'environment' => $environment,
                'memory' => 2048,
                'swap' => 0,
                'disk' => 6144,
                'io' => 500,
                'cpu' => 100,
                'threads' => null,
                'startup' => $egg->startup,
                'image' => $image,
                'database_limit' => 0,
                'allocation_limit' => 0,
                'backup_limit' => 0,
                'skip_scripts' => true, // files are staged by run.sh
                'start_on_completion' => false,
                'oom_disabled' => true,
            ]);
        }
        $seed['servers'][$name] = ['id' => $existing->id, 'uuid' => $existing->uuid, 'identifier' => $existing->uuidShort, 'port' => $port, 'egg' => $eggKey];
    }
}

file_put_contents($out, json_encode($seed, JSON_PRETTY_PRINT));
echo json_encode($seed) . "\n";
