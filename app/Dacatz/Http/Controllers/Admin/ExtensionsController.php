<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Dacatz\Models\Extension;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\UserPlan;

/**
 * Admin → Extensions: one switch per fork addition, optionally limited to
 * some user plans.
 */
class ExtensionsController extends Controller
{
    public function __construct(private AlertsMessageBag $alert, private ExtensionManager $extensions)
    {
    }

    public function index(): View
    {
        return view('dacatz::admin.extensions', [
            'catalogue' => Feature::CATALOGUE,
            'state' => $this->extensions->all(),
            'plans' => UserPlan::query()->with('user:id,username')->orderBy('id')->get()
                ->map(fn (UserPlan $plan) => ['id' => $plan->id, 'label' => ($plan->user?->username ?? 'user #' . $plan->user_id)])
                ->all(),
            'settingsLinks' => $this->settingsLinks(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (Feature::keys() as $key) {
            $rules["extensions.$key.enabled"] = ['sometimes', 'boolean'];
            $rules["extensions.$key.scope"] = ['sometimes', 'in:' . Extension::SCOPE_EVERYONE . ',' . Extension::SCOPE_PLANS];
            $rules["extensions.$key.plans"] = ['sometimes', 'array'];
            $rules["extensions.$key.plans.*"] = ['integer', 'exists:user_plans,id'];
        }
        $data = $request->validate($rules);

        // Wake on join only makes sense on top of auto-sleep.
        $warning = null;
        if (($data['extensions'][Feature::DOORBELL]['enabled'] ?? false) && !($data['extensions'][Feature::AUTO_SLEEP]['enabled'] ?? false)) {
            $data['extensions'][Feature::DOORBELL]['enabled'] = false;
            $warning = 'Wake on join needs Auto-sleep, so it was left off. Turn on Auto-sleep first.';
        }

        foreach (Feature::keys() as $key) {
            $row = $data['extensions'][$key] ?? [];
            $this->extensions->save(
                $key,
                (bool) ($row['enabled'] ?? false),
                (string) ($row['scope'] ?? Extension::SCOPE_EVERYONE),
                (array) ($row['plans'] ?? []),
            );
        }

        $this->alert->success('Extensions saved.')->flash();
        if ($warning !== null) {
            $this->alert->warning($warning)->flash();
        }

        return redirect()->route('admin.dacatz.extensions');
    }

    /**
     * Features with their own settings page. Filled in by later phases.
     *
     * @return array<string, string>
     */
    private function settingsLinks(): array
    {
        $links = ['wisard' => route('admin.settings.discord')];
        foreach (['box_guard' => 'admin.dacatz.box-guard', 'cord' => 'admin.dacatz.cord', 'auto_optimize' => 'admin.dacatz.optimize', 'auto_sleep' => 'admin.dacatz.sleep', 'doorbell' => 'admin.dacatz.doorbell'] as $key => $name) {
            if (\Illuminate\Support\Facades\Route::has($name)) {
                $links[$key] = route($name);
            }
        }

        return $links;
    }
}
