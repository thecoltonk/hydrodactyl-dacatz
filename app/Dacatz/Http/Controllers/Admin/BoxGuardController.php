<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Pterodactyl\Models\Node;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\BoxGuard\BoxMonitor;
use Pterodactyl\Dacatz\BoxGuard\NodeCapacity;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\BoxGuard\BoxGuardSettings;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Admin → Extensions → Box guard: capacity rules, alert thresholds and a live
 * view of every node.
 */
class BoxGuardController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private BoxGuardSettings $settings,
        private NodeCapacity $capacity,
        private ExtensionManager $extensions,
    ) {
    }

    public function index(): View
    {
        $nodes = [];
        foreach (Node::query()->orderBy('name')->get() as $node) {
            $samples = BoxMonitor::samples($node->id);
            $nodes[] = [
                'node' => $node,
                'physical' => $this->capacity->physical($node),
                'caps' => $this->capacity->caps($node),
                'committed' => $this->capacity->committed($node),
                'override' => $this->settings->node($node->id),
                'latest' => $samples === [] ? null : end($samples),
                'history' => array_slice($samples, -60),
            ];
        }

        return view('dacatz::admin.box-guard', [
            'enabled' => $this->extensions->enabled(Feature::BOX_GUARD),
            'settings' => $this->settings,
            'nodes' => $nodes,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (BoxGuardSettings::NUMBERS as $key => [, $min, $max]) {
            $rules[$key] = ['required', 'numeric', "min:$min", "max:$max"];
        }
        $rules['ram_reserve_gb'] = ['required', 'numeric', 'min:0', 'max:1024'];
        unset($rules['ram_reserve_mb']);
        $rules['dm_owners'] = ['sometimes', 'boolean'];
        $rules['maxed_memory'] = ['sometimes', 'boolean'];
        $rules['nodes'] = ['sometimes', 'array'];
        $rules['nodes.*.memory_gb'] = ['nullable', 'numeric', 'min:0', 'max:65536'];
        $rules['nodes.*.threads'] = ['nullable', 'integer', 'min:0', 'max:4096'];
        $rules['nodes.*.local_host'] = ['sometimes', 'boolean'];
        $data = $request->validate($rules);

        $nodes = [];
        foreach ((array) ($data['nodes'] ?? []) as $id => $row) {
            if (!Node::query()->whereKey((int) $id)->exists()) {
                continue;
            }
            $nodes[(string) (int) $id] = [
                'memory_mb' => isset($row['memory_gb']) && $row['memory_gb'] !== '' ? (int) round($row['memory_gb'] * 1024) : null,
                'threads' => isset($row['threads']) && $row['threads'] !== '' ? (int) $row['threads'] : null,
                'local_host' => (bool) ($row['local_host'] ?? false),
            ];
        }

        $data['ram_reserve_mb'] = (int) round($data['ram_reserve_gb'] * 1024);
        $data['dm_owners'] = $request->boolean('dm_owners');
        $data['maxed_memory'] = $request->boolean('maxed_memory');
        $data['nodes'] = $nodes;
        $this->settings->save($data);
        foreach (array_keys($nodes) as $id) {
            \Illuminate\Support\Facades\Cache::forget('dacatz:node-system:' . $id);
        }

        $this->alert->success('Box guard settings saved.')->flash();

        return redirect()->route('admin.dacatz.box-guard');
    }
}
