<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Dacatz\Models\OptimizeServer;
use Pterodactyl\Dacatz\Optimize\OptimizeSettings;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Admin → Extensions → Auto-optimize: the curated mod list (JSON), which
 * tweaks run, and recent results.
 */
class OptimizeController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private OptimizeSettings $settings,
        private ExtensionManager $extensions,
    ) {
    }

    public function index(): View
    {
        return view('dacatz::admin.optimize', [
            'enabled' => $this->extensions->enabled(Feature::AUTO_OPTIMIZE),
            'settings' => $this->settings,
            'modsJson' => json_encode($this->settings->mods(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'rows' => OptimizeServer::query()->with('server')->latest('updated_at')->limit(50)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'mods' => 'required|string|max:20000',
            'pregen_radius' => 'required|integer|min:0|max:50000',
            'default_on' => 'sometimes|boolean',
            'jvm_flags' => 'sometimes|boolean',
            'simulation_distance' => 'sometimes|boolean',
            'paper_tuning' => 'sometimes|boolean',
        ]);

        $mods = OptimizeSettings::normalizeMods(json_decode($data['mods'], true));
        if ($mods === null) {
            return redirect()->route('admin.dacatz.optimize')->withInput()->withErrors([
                'mods' => 'The mod list must be JSON like {"fabric": [{"slug": "lithium"}], "forge": [...]}, with Modrinth slugs.',
            ]);
        }

        $this->settings->save([
            'mods' => $mods,
            'pregen_radius' => (int) $data['pregen_radius'],
            'default_on' => $request->boolean('default_on'),
            'jvm_flags' => $request->boolean('jvm_flags'),
            'simulation_distance' => $request->boolean('simulation_distance'),
            'paper_tuning' => $request->boolean('paper_tuning'),
        ]);
        $this->alert->success('Auto-optimize settings saved.')->flash();

        return redirect()->route('admin.dacatz.optimize');
    }
}
