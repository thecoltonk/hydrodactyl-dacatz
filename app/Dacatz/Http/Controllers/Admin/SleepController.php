<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Pterodactyl\Models\UserPlan;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\Sleep\SleepSettings;
use Pterodactyl\Dacatz\Models\SleepServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/** Admin → Extensions → Auto-sleep: defaults, notifications, who's asleep. */
class SleepController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private SleepSettings $settings,
        private ExtensionManager $extensions,
    ) {
    }

    public function index(): View
    {
        return view('dacatz::admin.sleep', [
            'enabled' => $this->extensions->enabled(Feature::AUTO_SLEEP),
            'settings' => $this->settings,
            'plans' => UserPlan::query()->with('user')->where('sleep_minutes', '>', 0)->get(),
            'rows' => SleepServer::query()->with('server')
                ->where(fn ($q) => $q->whereNotNull('enabled')->orWhere('sleeping', true))
                ->orderByDesc('sleeping')->orderByDesc('slept_at')->limit(100)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'default_minutes' => 'required|integer|min:1|max:' . SleepSettings::MAX_MINUTES,
            'min_minutes' => 'required|integer|min:1|max:' . SleepSettings::MAX_MINUTES,
            'notify_owner' => 'sometimes|boolean',
            'notify_feed' => 'sometimes|boolean',
        ]);
        $this->settings->save([
            'default_minutes' => $data['default_minutes'],
            'min_minutes' => min($data['min_minutes'], $data['default_minutes']),
            'notify_owner' => $request->boolean('notify_owner'),
            'notify_feed' => $request->boolean('notify_feed'),
        ]);
        $this->alert->success('Auto-sleep settings saved.')->flash();

        return redirect()->route('admin.dacatz.sleep');
    }
}
