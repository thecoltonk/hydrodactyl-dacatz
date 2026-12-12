<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Pterodactyl\Models\Node;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Models\DoorbellNode;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Dacatz\Doorbell\DoorbellInstall;
use Pterodactyl\Dacatz\Doorbell\DoorbellSettings;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/** Admin → Auto-sleep → Wake on join: settings, per-node daemon status, install. */
class DoorbellController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private DoorbellSettings $settings,
        private ExtensionManager $extensions,
    ) {
    }

    public function index(): View
    {
        $daemons = DoorbellNode::query()->get()->keyBy('node_id');

        return view('dacatz::admin.doorbell', [
            'enabled' => $this->extensions->enabled(Feature::DOORBELL),
            'sleepEnabled' => $this->extensions->enabled(Feature::AUTO_SLEEP),
            'settings' => $this->settings,
            'nodes' => Node::query()->orderBy('name')->get(),
            'daemons' => $daemons,
            'binaries' => DoorbellInstall::binaries(),
            'paused' => SleepServer::query()->with('server')->where('doorbell_paused_until', '>', now())->get(),
            'install' => session('dacatz_doorbell_install'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'motd' => 'nullable|string|max:' . DoorbellSettings::MAX_MOTD,
            'api_port' => 'required|integer|min:1|max:65535',
            'default_on' => 'sometimes|boolean',
            'notify_owner' => 'sometimes|boolean',
        ]);
        $this->settings->save([
            'motd' => $data['motd'] ?? '',
            'api_port' => $data['api_port'],
            'default_on' => $request->boolean('default_on'),
            'notify_owner' => $request->boolean('notify_owner'),
        ]);
        $this->alert->success('Wake on join settings saved.')->flash();

        return redirect()->route('admin.dacatz.doorbell');
    }

    /** New token for a node's daemon. Shown once, inside the install command. */
    public function token(Node $node): RedirectResponse
    {
        $token = DoorbellNode::reset($node);
        $port = DoorbellNode::query()->where('node_id', $node->id)->value('api_port') ?: $this->settings->apiPort();

        $this->alert->success("New doorbell token for {$node->name}. The old one stopped working; run the command below on the node.")->flash();

        return redirect()->route('admin.dacatz.doorbell')->with('dacatz_doorbell_install', [
            'node' => $node->name,
            'command' => DoorbellInstall::command($node, $token, (int) $port),
        ]);
    }

    /** Forget a node's daemon (its token stops working). */
    public function destroy(Node $node): RedirectResponse
    {
        DoorbellNode::query()->where('node_id', $node->id)->delete();
        $this->alert->success("Removed the doorbell for {$node->name}.")->flash();

        return redirect()->route('admin.dacatz.doorbell');
    }

    /** Clear a server's abuse pause. */
    public function unpause(SleepServer $row): RedirectResponse
    {
        $row->forceFill(['doorbell_paused_until' => null, 'join_attempts' => null])->save();
        $this->alert->success('Wake on join resumed for ' . ($row->server?->name ?? 'that server') . '.')->flash();

        return redirect()->route('admin.dacatz.doorbell');
    }
}
