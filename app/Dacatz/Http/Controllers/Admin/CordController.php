<?php

namespace Pterodactyl\Dacatz\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Dacatz\Jobs\CordJob;
use Pterodactyl\Dacatz\Cord\CordSettings;
use Pterodactyl\Dacatz\Models\CordServer;
use Pterodactyl\Dacatz\Extensions\Feature;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Dacatz\Extensions\ExtensionManager;

/**
 * Admin → Extensions → Cord: bot token, default channel and name, the primary
 * server, and which servers have the bridge on.
 */
class CordController extends Controller
{
    public function __construct(
        private AlertsMessageBag $alert,
        private CordSettings $settings,
        private ExtensionManager $extensions,
    ) {
    }

    public function index(): View
    {
        $rows = CordServer::query()->with('server.user')->orderByDesc('enabled')->orderBy('server_id')->get();
        $primary = $this->settings->primaryServerId();
        $candidates = Server::query()
            ->whereIn('id', $rows->where('enabled', true)->pluck('server_id')->push($primary ?? 0))
            ->orderBy('name')
            ->get(['id', 'name', 'uuidShort']);

        return view('dacatz::admin.cord', [
            'enabled' => $this->extensions->enabled(Feature::CORD),
            'settings' => $this->settings,
            'rows' => $rows,
            'candidates' => $candidates,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bot_token' => 'nullable|string|min:50|max:120',
            'clear_token' => 'sometimes|boolean',
            'channel_id' => ['nullable', 'string', 'regex:/\A\d{5,32}\z/'],
            'server_name' => 'nullable|string|max:64',
            'primary_server_id' => 'nullable|integer|min:0',
            'name_in_start_stop' => 'sometimes|boolean',
            'project' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_\-]{1,64}\z/'],
            'config_path' => ['nullable', 'string', 'max:191', 'ends_with:.toml', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '' && !CordSettings::safeRelativePath($value)) {
                    $fail('The config path must be relative to the server folder, like config/simple-discord-link.toml.');
                }
            }],
        ]);

        $primary = (int) ($data['primary_server_id'] ?? 0);
        if ($primary > 0 && !Server::query()->whereKey($primary)->exists()) {
            $primary = 0;
        }

        $this->settings->save([
            'bot_token' => $data['bot_token'] ?? '',
            'clear_token' => $request->boolean('clear_token'),
            'channel_id' => $data['channel_id'] ?? '',
            'server_name' => $data['server_name'] ?? '',
            'primary_server_id' => $primary,
            'name_in_start_stop' => $request->boolean('name_in_start_stop'),
            'project' => $data['project'] ?? '',
            'config_path' => $data['config_path'] ?? '',
        ]);

        // Re-render every live server's config so the change takes effect on its next restart.
        $active = CordServer::query()->where('enabled', true)->where('status', CordServer::STATUS_ACTIVE)->pluck('server_id');
        if ($this->settings->hasToken()) {
            foreach ($active as $serverId) {
                CordJob::dispatch((int) $serverId, CordJob::CONFIG);
            }
        }

        $this->alert->success($active->isEmpty() || !$this->settings->hasToken()
            ? 'Cord settings saved.'
            : sprintf('Cord settings saved. Updated the config on %d server(s); it applies on their next restart.', $active->count()))->flash();

        return redirect()->route('admin.dacatz.cord');
    }
}
