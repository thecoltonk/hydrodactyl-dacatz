<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\User;
use Pterodactyl\Models\UserPlan;

/**
 * Admin form on the user page: the total RAM / CPU / storage / servers a user
 * can spread across servers they create themselves.
 */
class UserPlanController extends Controller
{
    public function __construct(private AlertsMessageBag $alert)
    {
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $saved = self::apply($request, $user);
        $this->alert->success($saved ? 'Server plan saved.' : 'Server plan removed. Their existing servers are untouched.')->flash();

        return redirect()->route('admin.users.view', $user->id);
    }

    /**
     * Validate the plan_* fields and save (or remove) the user's plan.
     * Shared by the user page and the create-user form. Returns true if a plan is set.
     */
    public static function apply(Request $request, User $user): bool
    {
        $data = $request->validate(self::rules());
        if (!$request->boolean('plan_enabled')) {
            UserPlan::query()->where('user_id', $user->id)->delete();

            return false;
        }

        $values = [
            'memory' => (int) round((float) $data['plan_memory_gb'] * 1024),
            'cpu' => (int) round((float) $data['plan_cpu_cores'] * 100),
            'disk' => (int) round((float) $data['plan_disk_gb'] * 1024),
            'servers' => (int) ($data['plan_servers'] ?? 0),
            'limit_mode' => $data['plan_limit_mode'] ?? UserPlan::MODE_ALLOCATED,
        ];
        // Da Catz auto-sleep default (minutes with nobody online; 0 = off). The
        // field is only on the form while auto-sleep is on; otherwise keep the value.
        if (array_key_exists('plan_sleep_minutes', $data)) {
            $values['sleep_minutes'] = (int) ($data['plan_sleep_minutes'] ?? 0) ?: null;
        }
        // Da Catz wake on join default ('' = admin default). Same rule: only when on the form.
        if (array_key_exists('plan_wake_on_join', $data)) {
            $values['wake_on_join'] = ($data['plan_wake_on_join'] ?? '') === '' || $data['plan_wake_on_join'] === null ? null : (bool) $data['plan_wake_on_join'];
        }
        UserPlan::query()->updateOrCreate(['user_id' => $user->id], $values);

        return true;
    }

    public static function rules(): array
    {
        return [
            'plan_enabled' => ['sometimes', 'boolean'],
            'plan_memory_gb' => ['required_if:plan_enabled,1', 'nullable', 'numeric', 'min:0.5', 'max:1024'],
            'plan_cpu_cores' => ['required_if:plan_enabled,1', 'nullable', 'numeric', 'min:0.5', 'max:512'],
            'plan_disk_gb' => ['required_if:plan_enabled,1', 'nullable', 'numeric', 'min:1', 'max:10240'],
            'plan_servers' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'plan_limit_mode' => ['nullable', 'in:' . UserPlan::MODE_ALLOCATED . ',' . UserPlan::MODE_CONCURRENT],
            'plan_sleep_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'plan_wake_on_join' => ['nullable', 'in:0,1'],
        ];
    }
}
